<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A user whose role grants nothing must not reach the pages and actions that
 * used to skip their permission check (found by tests/tools/permission_probe.php),
 * and lookups by id must stay inside the user's own business.
 */
class PermissionsTest extends TestCase
{
    use UsesDemoBusiness;

    private $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function actAsUserWithoutPermissions(?string $role_name = null): User
    {
        $role = $role_name ? Role::where('name', $role_name)->firstOrFail()
            : Role::create(['name' => 'NoPermTest#'.$this->business_id, 'guard_name' => 'web', 'business_id' => $this->business_id, 'is_default' => 0]);
        $username = 'perm_test_'.($role_name ? 'role' : 'none');
        $user = User::create(['surname' => '', 'first_name' => 'No', 'last_name' => 'Perm', 'username' => $username,
            'email' => $username.'@example.invalid', 'password' => bcrypt('x'), 'business_id' => $this->business_id,
            'language' => 'en', 'allow_login' => 1, 'status' => 'active', 'user_type' => 'user', ]);
        $user->assignRole($role->name);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user);

        return $user;
    }

    public function test_pages_and_actions_that_skipped_their_check_now_refuse_a_user_without_permissions()
    {
        $this->actAsUserWithoutPermissions();

        foreach (['/reports/get-profit/product', '/reports/get-stock-value', '/variation-templates/create',
            '/warranties/create', '/group-taxes/create', '/taxonomies?type=product', '/service-staff-availability', ] as $url) {
            $this->get($url, $this->ajax)->assertForbidden();
        }

        $this->post('/taxonomies', ['name' => 'X', 'category_type' => 'product'], $this->ajax)->assertForbidden();
        $this->post('/variation-templates', ['name' => 'X', 'variation_values' => ['a']], $this->ajax)->assertForbidden();
        $this->post('/warranties', ['name' => 'X', 'duration' => 1, 'duration_type' => 'months'], $this->ajax)->assertForbidden();
    }

    public function test_categories_cannot_be_filed_under_an_unknown_type()
    {
        $this->post('/taxonomies', ['name' => 'X', 'category_type' => 'invented'], $this->ajax)->assertNotFound();
        $this->assertFalse(DB::table('categories')->where('category_type', 'invented')->exists());
    }

    public function test_notes_accept_only_known_record_types()
    {
        $this->post('/note-documents', ['heading' => 'X', 'notable_id' => 1, 'notable_type' => 'App\\Transaction'], $this->ajax)
            ->assertJson(['success' => false]);
        $this->assertFalse(DB::table('document_and_notes')->where('heading', 'X')->exists());
    }

    public function test_a_leave_request_can_be_cancelled_only_by_its_owner_or_a_manager()
    {
        $employee_id = DB::table('employees')->insertGetId([
            'business_id' => $this->business_id, 'employee_code' => 'PERM-TEST', 'first_name' => 'Leave',
            'user_id' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $leave_type_id = DB::table('leave_types')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'Perm test leave', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('leave_requests')->insertGetId([
            'business_id' => $this->business_id, 'employee_id' => $employee_id, 'leave_type_id' => $leave_type_id,
            'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'days_requested' => 1,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actAsUserWithoutPermissions();
        $this->post("/hr/leave-requests/{$id}/cancel", [], $this->ajax)->assertForbidden();
        $this->assertSame('pending', DB::table('leave_requests')->where('id', $id)->value('status'));

        // the employee's own user may cancel it
        $this->actingAs($this->user);
        $this->post("/hr/leave-requests/{$id}/cancel", [], $this->ajax)->assertJson(['success' => true]);
        $this->assertSame('cancelled', DB::table('leave_requests')->where('id', $id)->value('status'));
    }

    public function test_supplier_stock_report_stays_inside_the_business()
    {
        $other_supplier = DB::table('contacts')->where('business_id', '!=', $this->business_id)->where('type', 'supplier')
            ->whereExists(function ($q) {
                $q->from('transactions')->whereColumn('transactions.contact_id', 'contacts.id')->where('type', 'purchase');
            })->value('id');
        if (empty($other_supplier)) {
            $this->markTestSkipped('No other business has a supplier with purchases.');
        }

        $response = $this->get("/contacts/stock-report/{$other_supplier}", $this->ajax);
        $response->assertOk();
        $this->assertSame(0, $response->json('recordsTotal') ?? 0);
    }

    public function test_a_cashier_sees_and_closes_only_their_own_register()
    {
        $admin_register = DB::table('cash_registers')->insertGetId([
            'business_id' => $this->business_id, 'location_id' => $this->location_id, 'user_id' => $this->user->id,
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $cashier = $this->actAsUserWithoutPermissions('Cashier#'.$this->business_id);

        $this->get("/cash-register/{$admin_register}", $this->ajax)->assertForbidden();
        $this->get("/cash-register/close-register/{$admin_register}", $this->ajax)->assertForbidden();
        $this->post('/cash-register/close-register', ['user_id' => $this->user->id, 'closing_amount' => 0])->assertForbidden();
        $this->assertSame('open', DB::table('cash_registers')->where('id', $admin_register)->value('status'));

        // with no register of their own the details modal says so instead of failing
        $this->get('/cash-register/register-details', $this->ajax)->assertNotFound();

        // the cashier still cannot open the items report (purchase prices and profit)
        $this->get('/reports/items-report', $this->ajax)->assertForbidden();

        // ...but opens, reads and closes their own, at a location they work at
        \Spatie\Permission\Models\Permission::findOrCreate('location.'.$this->location_id, 'web');
        $cashier->givePermissionTo('location.'.$this->location_id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->post('/cash-register', ['location_id' => $this->location_id, 'amount' => 0])->assertRedirect();
        $this->get('/cash-register/register-details', $this->ajax)->assertOk();
        $this->post('/cash-register/close-register', ['user_id' => $cashier->id, 'closing_amount' => 0])
            ->assertSessionHas('status.success', 1);
        $this->assertSame('close', DB::table('cash_registers')->where('user_id', $cashier->id)->value('status'));
    }

    public function test_registers_of_another_business_stay_hidden_even_from_its_admin()
    {
        $other = DB::table('users')->where('business_id', '!=', $this->business_id)->value('id');
        if (empty($other)) {
            $this->markTestSkipped('No user in another business.');
        }
        $register = DB::table('cash_registers')->insertGetId([
            'business_id' => DB::table('users')->where('id', $other)->value('business_id'), 'user_id' => $other,
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->get("/cash-register/{$register}", $this->ajax)->assertNotFound();
        $this->post('/cash-register/close-register', ['user_id' => $other, 'closing_amount' => 0])->assertNotFound();
        $this->assertSame('open', DB::table('cash_registers')->where('id', $register)->value('status'));
    }

    public function test_media_can_be_attached_only_to_a_sale()
    {
        $this->post('/attach-medias-to-model', ['model_id' => $this->user->id, 'model_type' => 'App\\User'], $this->ajax)
            ->assertForbidden();
    }
}
