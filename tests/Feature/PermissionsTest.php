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

    private function actAsUserWithoutPermissions(): User
    {
        $role = Role::create(['name' => 'NoPermTest#'.$this->business_id, 'guard_name' => 'web', 'business_id' => $this->business_id, 'is_default' => 0]);
        $user = User::create(['surname' => '', 'first_name' => 'No', 'last_name' => 'Perm', 'username' => 'noperm_test',
            'email' => 'noperm_test@example.invalid', 'password' => bcrypt('x'), 'business_id' => $this->business_id,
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
}
