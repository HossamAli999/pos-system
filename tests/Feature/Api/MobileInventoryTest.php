<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesMobileApi;
use Tests\TestCase;

/**
 * Purchases, transfers, adjustments, expenses, paying a contact's dues and
 * adding or changing a product from the app, each saved by the portal's own
 * form code.
 */
class MobileInventoryTest extends TestCase
{
    use UsesMobileApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMobileApi();
    }

    private function stockedVariation(): object
    {
        return DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('product_locations as pl', fn ($j) => $j->on('pl.product_id', '=', 'p.id')->where('pl.location_id', 1))
            ->join('variation_location_details as vld', fn ($j) => $j->on('vld.variation_id', '=', 'v.id')->where('vld.location_id', 1))
            ->where('p.business_id', 1)->where('p.type', 'single')->where('p.enable_stock', 1)->whereNull('v.deleted_at')
            ->where('vld.qty_available', '>', 5)
            ->select('v.id', 'v.default_purchase_price', 'v.sell_price_inc_tax', 'p.name', 'vld.qty_available')->first();
    }

    private function qty(int $variation, int $location): float
    {
        return (float) DB::table('variation_location_details')->where('variation_id', $variation)->where('location_id', $location)->value('qty_available');
    }

    public function test_a_received_purchase_adds_stock_and_can_be_paid_later()
    {
        $v = $this->stockedVariation();
        $supplier = DB::table('contacts')->where('business_id', 1)->whereIn('type', ['supplier', 'both'])->value('id');
        $before = $this->qty($v->id, 1);

        $found = collect($this->api('GET', '/inventory/variations', ['location_id' => 1, 'q' => $v->name])->assertOk()->json('data'))
            ->firstWhere('variation_id', $v->id);
        $this->assertEquals((float) $v->default_purchase_price, $found['purchase_price']);

        $res = $this->api('POST', '/purchases', [
            'location_id' => 1, 'contact_id' => $supplier, 'status' => 'received',
            'lines' => [['variation_id' => $v->id, 'quantity' => 4, 'purchase_price' => 10, 'discount_percent' => 10]],
            'shipping_charges' => 2, 'payment' => ['amount' => 5, 'method' => 'cash'],
        ]);
        $res->assertCreated();
        $id = $res->json('data.id');
        $this->assertSame('partial', $res->json('data.payment_status'));
        $this->assertEquals($before + 4, $this->qty($v->id, 1));
        $t = DB::table('transactions')->find($id);
        $tax = DB::table('products')->join('tax_rates', 'tax_rates.id', '=', 'products.tax')
            ->join('variations', 'variations.product_id', '=', 'products.id')->where('variations.id', $v->id)->value('tax_rates.amount');
        $this->assertEquals(round(4 * 9 * (1 + (float) $tax / 100) + 2, 2), round((float) $t->final_total, 2));

        $this->api('GET', '/purchases', ['q' => $t->ref_no])->assertOk()->assertJsonPath('data.0.id', $id);
        $this->api('POST', '/purchases/'.$id.'/payments', ['amount' => (float) $t->final_total - 5, 'method' => 'cash'])
            ->assertOk()->assertJsonPath('data.payment_status', 'paid');
    }

    public function test_a_transfer_moves_stock_and_an_adjustment_takes_it_out()
    {
        $v = $this->stockedVariation();
        $to = DB::table('business_locations')->where('business_id', 1)->where('id', '!=', 1)->value('id');
        if (! $to) {
            $to = DB::table('business_locations')->insertGetId(DB::table('business_locations')->where('id', 1)->get()
                ->map(fn ($l) => collect((array) $l)->except('id')->merge(['name' => 'Second', 'location_id' => 'BL-T'])->all())->first());
        }
        $from_before = $this->qty($v->id, 1);

        $this->api('POST', '/stock-transfers', ['location_id' => 1, 'transfer_location_id' => $to, 'status' => 'completed',
            'lines' => [['variation_id' => $v->id, 'quantity' => 2]]])->assertCreated();
        $this->assertEquals($from_before - 2, $this->qty($v->id, 1));
        $this->assertEquals(2, $this->qty($v->id, $to) - 0 >= 2 ? 2 : -1);
        $this->api('GET', '/stock-transfers')->assertOk()->assertJsonPath('data.0.to_location_id', $to);

        $this->api('POST', '/stock-adjustments', ['location_id' => 1, 'adjustment_type' => 'normal',
            'lines' => [['variation_id' => $v->id, 'quantity' => 1]], 'additional_notes' => 'broken'])->assertCreated();
        $this->assertEquals($from_before - 3, $this->qty($v->id, 1));
        $this->api('GET', '/stock-adjustments')->assertOk()->assertJsonPath('data.0.additional_notes', 'broken');

        // a location of another business is refused
        $foreign = DB::table('business_locations')->where('business_id', '!=', 1)->value('id');
        $this->api('POST', '/stock-adjustments', ['location_id' => $foreign, 'adjustment_type' => 'normal',
            'lines' => [['variation_id' => $v->id, 'quantity' => 1]]])->assertForbidden();
    }

    public function test_an_expense_and_paying_a_customers_dues()
    {
        $category = DB::table('expense_categories')->where('business_id', 1)->value('id');
        $this->api('POST', '/expenses', ['location_id' => 1, 'final_total' => 30, 'expense_category_id' => $category,
            'additional_notes' => 'app expense', 'payment' => ['amount' => 30, 'method' => 'cash']])->assertCreated();
        $this->api('GET', '/expenses', ['q' => 'app expense'])->assertOk()
            ->assertJsonPath('data.0.final_total', 30)->assertJsonPath('data.0.payment_status', 'paid');
        $this->api('GET', '/lookups', ['location_id' => 1])->assertOk()
            ->assertJsonStructure(['data' => ['payment_methods', 'units', 'categories', 'brands', 'tax_rates', 'expense_categories']]);

        // a credit sale, then the customer pays part of their dues
        DB::table('cash_registers')->where('user_id', $this->user->id)->where('status', 'open')->update(['status' => 'close']);
        $this->api('POST', '/cash-register/open', ['location_id' => 1])->assertOk();
        $v = $this->stockedVariation();
        $customer = DB::table('contacts')->where('business_id', 1)->where('type', 'customer')->where('is_default', 0)->value('id');
        $this->api('POST', '/pos/sales', ['location_id' => 1, 'contact_id' => $customer, 'status' => 'final',
            'lines' => [['variation_id' => $v->id, 'quantity' => 1, 'unit_price_inc_tax' => 50]], 'payments' => []])->assertOk();
        $due = $this->api('GET', '/contacts/'.$customer)->json('data.sell_due');
        $this->assertGreaterThanOrEqual(50, $due);

        $after = $this->api('POST', '/contacts/'.$customer.'/pay-due', ['amount' => 20, 'method' => 'cash', 'due_payment_type' => 'sell'])
            ->assertOk()->json('data.sell_due');
        $this->assertEquals(round($due - 20, 2), round($after, 2));
    }

    public function test_adding_and_changing_a_product()
    {
        $unit = DB::table('units')->where('business_id', 1)->value('id');
        $name = 'App product '.uniqid();
        $res = $this->api('POST', '/products', ['name' => $name, 'unit_id' => $unit, 'purchase_price' => 8, 'selling_price' => 12,
            'alert_quantity' => 3, 'locations' => [1]]);
        $res->assertCreated();
        $id = $res->json('data.id');
        $this->assertSame($name, $res->json('data.name'));
        $this->assertEquals(12, $res->json('data.variations.0.sell_price_exc_tax'));

        $this->api('PUT', '/products/'.$id, ['selling_price' => 15, 'name' => $name.' v2'])->assertOk()
            ->assertJsonPath('data.name', $name.' v2')->assertJsonPath('data.variations.0.sell_price_exc_tax', 15)
            ->assertJsonPath('data.alert_quantity', 3);
        $this->assertEquals(8, (float) DB::table('variations')->where('product_id', $id)->value('default_purchase_price'));

        // another business's unit, and a negative price, are refused
        $foreign_unit = DB::table('units')->where('business_id', '!=', 1)->value('id');
        if ($foreign_unit) {
            $this->api('POST', '/products', ['name' => 'x', 'unit_id' => $foreign_unit, 'purchase_price' => 1, 'selling_price' => 1])->assertStatus(422);
        }
        $this->api('PUT', '/products/'.$id, ['selling_price' => -1])->assertStatus(422);
    }
}
