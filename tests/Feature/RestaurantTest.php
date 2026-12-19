<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Restaurant: table bookings that do not clash, who may change a booking,
 * tables kept to the business's locations, and modifiers priced by the
 * server.
 */
class RestaurantTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        // the session copies the business, modules included, on the first request
        $modules = json_decode(DB::table('business')->where('id', $this->business_id)->value('enabled_modules') ?: '[]', true) ?: [];
        DB::table('business')->where('id', $this->business_id)->update(['enabled_modules' => json_encode(array_values(array_unique(array_merge($modules, ['tables', 'modifiers', 'booking']))))]);
    }

    private function at(string $time): string
    {
        $business = DB::table('business')->find($this->business_id);

        return \Carbon::parse('2027-06-10 '.$time)->format($business->date_format.' '.($business->time_format == 12 ? 'h:i A' : 'H:i'));
    }

    private function customer(): int
    {
        return DB::table('contacts')->insertGetId([
            'business_id' => $this->business_id, 'type' => 'customer', 'name' => 'Guest '.uniqid(), 'mobile' => '0100',
            'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function table(): int
    {
        return DB::table('res_tables')->insertGetId([
            'business_id' => $this->business_id, 'location_id' => $this->location_id, 'name' => 'T'.uniqid(),
            'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function book(int $contact, ?int $table, string $from, string $to): array
    {
        return $this->post('/bookings', [
            'contact_id' => $contact, 'location_id' => $this->location_id, 'res_table_id' => $table,
            'booking_start' => $this->at($from), 'booking_end' => $this->at($to), 'booking_note' => '',
        ], $this->ajax)->assertOk()->json();
    }

    public function test_a_table_is_not_booked_twice_for_the_same_time()
    {
        $table = $this->table();
        [$a, $b, $c] = [$this->customer(), $this->customer(), $this->customer()];

        $this->assertSame(1, $this->book($a, $table, '18:00', '20:00')['success']);
        $this->assertSame(0, $this->book($b, $table, '19:00', '21:00')['success'], 'another guest, same table, overlapping');
        $this->assertSame(0, $this->book($b, $table, '17:00', '22:00')['success'], 'a booking that covers the first one');
        $this->assertSame(1, $this->book($b, $table, '20:00', '22:00')['success'], 'starts as the first ends');
        $this->assertSame(0, $this->book($c, $table, '23:00', '22:30')['success'], 'ends before it starts');

        // a cancelled booking frees the table
        $first = DB::table('bookings')->where('contact_id', $a)->value('id');
        $this->put('/bookings/'.$first, ['booking_status' => 'cancelled'], $this->ajax)->assertJson(['success' => 1]);
        $this->assertSame(1, $this->book($c, $table, '18:00', '19:30')['success']);

        $this->put('/bookings/'.$first, ['booking_status' => 'whatever'], $this->ajax)->assertJson(['success' => 0]);
        $this->assertSame('cancelled', DB::table('bookings')->where('id', $first)->value('booking_status'));
    }

    public function test_bookings_keep_to_the_business_and_to_their_owner()
    {
        $other_business = DB::table('business')->where('id', '!=', $this->business_id)->value('id');
        $foreign_contact = DB::table('contacts')->where('business_id', $other_business)->value('id');
        $foreign_location = DB::table('business_locations')->where('business_id', $other_business)->value('id');

        $this->assertSame(0, $this->book($foreign_contact, null, '12:00', '13:00')['success']);
        $this->assertSame(0, DB::table('bookings')->where('contact_id', $foreign_contact)->count());

        // a table can only go in one of this business's locations
        $this->post('/modules/tables', ['name' => 'Patio', 'location_id' => $foreign_location], $this->ajax)->assertJson(['success' => false]);
        $this->assertSame(0, DB::table('res_tables')->where('location_id', $foreign_location)->where('name', 'Patio')->count());

        // the admin's booking, seen by someone allowed only their own
        $this->book($this->customer(), null, '12:00', '13:00');
        $booking = DB::table('bookings')->where('business_id', $this->business_id)->max('id');
        $cashier = User::where('business_id', $this->business_id)->where('username', 'cashier')->first();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $cashier->givePermissionTo('crud_own_bookings');
        $this->actingAs($cashier);
        session(['user.id' => $cashier->id]);

        $this->put('/bookings/'.$booking, ['booking_status' => 'cancelled'], $this->ajax)->assertJson(['success' => 0]);
        $this->delete('/bookings/'.$booking, [], $this->ajax)->assertJson(['success' => 0]);
        $this->assertSame('booked', DB::table('bookings')->where('id', $booking)->value('booking_status'));
    }

    public function test_modifiers_are_priced_from_the_modifier_not_the_form()
    {
        $this->post('/modules/modifiers', ['name' => 'Bad', 'modifier_name' => ['Cheese'], 'modifier_price' => ['-3']], $this->ajax)->assertJson(['success' => 0]);
        $this->assertSame(0, DB::table('products')->where('business_id', $this->business_id)->where('name', 'Bad')->count());

        $this->post('/modules/modifiers', ['name' => 'Extras', 'modifier_name' => ['Cheese'], 'modifier_price' => ['5']], $this->ajax)->assertJson(['success' => 1]);
        $set = DB::table('products')->where('business_id', $this->business_id)->where('type', 'modifier')->where('name', 'Extras')->value('id');
        $cheese = DB::table('variations')->where('product_id', $set)->value('id');

        $this->openCashRegister();
        $v = $this->stockedVariation(1);
        $price = (float) DB::table('variations')->where('id', $v->variation_id)->value('sell_price_inc_tax');
        $response = $this->post('/pos', [
            'location_id' => $this->location_id,
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->where('is_default', 1)->value('id'),
            'price_group' => 0, 'sell_price_tax' => 'includes', 'transaction_date' => $this->formDate(), 'status' => 'final',
            'products' => [1 => [
                'product_type' => 'single', 'product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'enable_stock' => 1,
                'quantity' => 1, 'unit_price' => $price, 'unit_price_inc_tax' => $price,
                'line_discount_type' => 'fixed', 'line_discount_amount' => 0, 'item_tax' => 0, 'tax_id' => '',
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id, 'base_unit_multiplier' => 1,
                // the form says the cheese is nearly free
                'modifier' => [$cheese], 'modifier_price' => ['0.01'], 'modifier_quantity' => [1], 'modifier_set_id' => [$set],
            ]],
            'discount_type' => 'percentage', 'discount_amount' => 0, 'rp_redeemed' => 0, 'rp_redeemed_amount' => 0,
            'tax_rate_id' => '', 'tax_calculation_amount' => 0, 'shipping_details' => '', 'shipping_charges' => 0,
            'advance_balance' => 0, 'sale_note' => '', 'staff_note' => '', 'final_total' => $price + 5,
            'payment' => [['amount' => $price + 5, 'method' => 'cash'], 'change_return' => ['method' => 'cash']],
        ], $this->ajax);
        $response->assertJson(['success' => 1]);

        $line = DB::table('transaction_sell_lines')->where('variation_id', $cheese)->where('children_type', 'modifier')->orderByDesc('id')->first();
        $this->assertNotNull($line);
        $this->assertEquals(5, (float) $line->unit_price_inc_tax);
    }
}
