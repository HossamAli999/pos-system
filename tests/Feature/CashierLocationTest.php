<?php

namespace Tests\Feature;

use App\Transaction;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A cashier who may work at one location only: sales, payments and other
 * transactions of the business's other locations are hidden from the lists,
 * and must not be reachable by id or recorded by a changed location_id.
 */
class CashierLocationTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private User $cashier;

    private int $other_location;

    private int $other_sale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();

        // the demo cashier: role Cashier#1 and the permission for location 1 only
        $this->cashier = User::where('business_id', $this->business_id)->where('username', 'cashier')->firstOrFail();
        $this->assertSame([$this->location_id], array_map('intval', (array) $this->cashier->permitted_locations($this->business_id)));

        $this->other_location = DB::table('business_locations')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'Second branch', 'country' => 'EG', 'state' => 'C', 'city' => 'C',
            'zip_code' => '1', 'invoice_scheme_id' => 1, 'invoice_layout_id' => 1, 'sale_invoice_layout_id' => 1,
            'selling_price_group_id' => null, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $contact = DB::table('contacts')->where('business_id', $this->business_id)->where('type', 'customer')->value('id');
        $this->other_sale = DB::table('transactions')->insertGetId([
            'business_id' => $this->business_id, 'location_id' => $this->other_location, 'type' => 'sell', 'status' => 'final',
            'payment_status' => 'paid', 'contact_id' => $contact, 'invoice_no' => 'BRANCH2-1', 'transaction_date' => now(),
            'total_before_tax' => 10, 'final_total' => 10, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->cashier);
    }

    public function test_a_sale_of_another_location_is_not_opened_edited_printed_or_deleted()
    {
        $id = $this->other_sale;
        $this->get("/sells/$id", $this->ajax)->assertForbidden();
        $this->get("/pos/$id/edit")->assertForbidden();
        $this->get("/sells/$id/print", $this->ajax)->assertForbidden();
        $this->get("/download-sells/$id/pdf")->assertForbidden();
        $this->delete("/pos/$id", [], $this->ajax)->assertForbidden();

        $this->assertNotNull(DB::table('transactions')->find($id));
    }

    public function test_a_payment_of_another_location_is_not_shown()
    {
        $payment = DB::table('transaction_payments')->insertGetId([
            'transaction_id' => $this->other_sale, 'business_id' => $this->business_id, 'amount' => 10, 'method' => 'cash',
            'paid_on' => now(), 'created_by' => 1, 'payment_ref_no' => 'SP-BRANCH2', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->get("/payments/view-payment/$payment", $this->ajax)->assertForbidden();
        $this->get("/payments/add_payment/{$this->other_sale}", $this->ajax)->assertForbidden();
    }

    public function test_its_own_location_still_works()
    {
        $own = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell')
            ->where('location_id', $this->location_id)->value('id');

        $this->get("/sells/$own", $this->ajax)->assertOk();
    }

    public function test_nothing_is_recorded_at_another_location()
    {
        $data = ['business_id' => $this->business_id, 'type' => 'expense', 'status' => 'final', 'payment_status' => 'due',
            'transaction_date' => now(), 'final_total' => 5, 'created_by' => $this->cashier->id];

        Transaction::create($data + ['location_id' => $this->location_id]);

        $this->expectException(\InvalidArgumentException::class);
        Transaction::create($data + ['location_id' => $this->other_location]);
    }

    public function test_a_sale_is_not_moved_to_another_location()
    {
        $own = Transaction::where('business_id', $this->business_id)->where('type', 'sell')
            ->where('location_id', $this->location_id)->firstOrFail();

        $this->expectException(\InvalidArgumentException::class);
        $own->update(['location_id' => $this->other_location]);
    }
}
