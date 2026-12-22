<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A stock manager: products, purchases and stock, suppliers to look up, one
 * location. Customers and other locations' stock movements stay out of reach.
 */
class StockManagerTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private array $branch = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();

        $role = Role::create(['name' => 'StockManager#'.$this->business_id, 'business_id' => $this->business_id, 'guard_name' => 'web']);
        $role->givePermissionTo(['product.view', 'product.create', 'product.update', 'purchase.view', 'purchase.create', 'purchase.update',
            'supplier.view', 'stock_report.view']);
        $user = User::create(['surname' => '', 'first_name' => 'Stock', 'last_name' => 'Keeper', 'username' => 'stock_keeper_test',
            'email' => 'stock_keeper@example.invalid', 'password' => bcrypt('x'), 'business_id' => $this->business_id, 'language' => 'en',
            'allow_login' => 1, 'status' => 'active', 'user_type' => 'user']);
        $user->assignRole($role->name);
        $user->givePermissionTo(Permission::findOrCreate('location.'.$this->location_id, 'web'));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['Second', 'Third'] as $name) {
            $this->branch[] = DB::table('business_locations')->insertGetId([
                'business_id' => $this->business_id, 'name' => "$name branch", 'country' => 'EG', 'state' => 'C', 'city' => 'C',
                'zip_code' => '1', 'invoice_scheme_id' => 1, 'invoice_layout_id' => 1, 'sale_invoice_layout_id' => 1,
                'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->actingAs($user);
    }

    private function transfer(int $from, int $to): int
    {
        $row = ['business_id' => $this->business_id, 'status' => 'pending', 'ref_no' => 'TR-'.$from.'-'.$to,
            'transaction_date' => now(), 'final_total' => 0, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()];
        $id = DB::table('transactions')->insertGetId($row + ['location_id' => $from, 'type' => 'sell_transfer']);
        DB::table('transactions')->insert($row + ['location_id' => $to, 'type' => 'purchase_transfer', 'transfer_parent_id' => $id]);

        return $id;
    }

    public function test_a_supplier_lookup_does_not_open_customers()
    {
        $customer = DB::table('contacts')->where('business_id', $this->business_id)->where('type', 'customer')->value('id');
        $supplier = DB::table('contacts')->where('business_id', $this->business_id)->where('type', 'supplier')->value('id');

        $this->get("/contacts/$customer")->assertForbidden();
        $this->get("/contacts/payments/$customer", $this->ajax)->assertForbidden();
        $this->get("/contacts/$supplier")->assertOk();
    }

    public function test_stock_transfers_are_reached_from_either_of_their_locations_only()
    {
        $elsewhere = $this->transfer($this->branch[0], $this->branch[1]);
        $incoming = $this->transfer($this->branch[0], $this->location_id);

        $this->get("/stock-transfers/$elsewhere", $this->ajax)->assertForbidden();
        $this->get("/stock-transfers/print/$elsewhere", $this->ajax)->assertForbidden();
        $this->get("/stock-transfers/$incoming", $this->ajax)->assertOk();

        $listed = collect($this->get('/stock-transfers?draw=1&start=0&length=100', $this->ajax)->json('data'))->pluck('ref_no');
        $this->assertContains('TR-'.$this->branch[0].'-'.$this->location_id, $listed);
        $this->assertNotContains('TR-'.$this->branch[0].'-'.$this->branch[1], $listed);
    }

    public function test_a_purchase_order_of_another_location_is_not_opened()
    {
        $id = DB::table('transactions')->insertGetId(['business_id' => $this->business_id, 'location_id' => $this->branch[0],
            'type' => 'purchase_order', 'status' => 'ordered', 'ref_no' => 'PO-ELSEWHERE', 'transaction_date' => now(),
            'final_total' => 0, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->get("/purchase-order/$id", $this->ajax)->assertForbidden();
        $this->get("/download-purchase-order/$id/pdf")->assertForbidden();
    }
}
