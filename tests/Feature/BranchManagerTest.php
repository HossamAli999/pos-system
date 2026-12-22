<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A branch manager who may manage users and roles, limited to one location:
 * nobody gives more than they have, so they give only their own location and
 * their own permissions, and manage only the users of their location.
 */
class BranchManagerTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private int $other_location;

    private User $manager;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();

        $this->role = Role::create(['name' => 'BranchManager#'.$this->business_id, 'business_id' => $this->business_id, 'guard_name' => 'web']);
        $this->role->givePermissionTo(['user.view', 'user.create', 'user.update', 'user.delete', 'roles.view', 'roles.create', 'roles.update',
            'roles.delete', 'sell.view', 'sell.create']);
        $this->manager = $this->makeUser('branch_manager_test', $this->role->name, ['location.'.$this->location_id]);

        $this->other_location = DB::table('business_locations')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'Second branch', 'country' => 'EG', 'state' => 'C', 'city' => 'C',
            'zip_code' => '1', 'invoice_scheme_id' => 1, 'invoice_layout_id' => 1, 'sale_invoice_layout_id' => 1,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // as the locations form creates it
        Permission::findOrCreate('location.'.$this->other_location, 'web');
        $this->actingAs($this->manager);
    }

    private function makeUser(string $username, string $role, array $permissions): User
    {
        $user = User::create(['surname' => '', 'first_name' => $username, 'last_name' => '', 'username' => $username,
            'email' => $username.'@example.invalid', 'password' => bcrypt('x'), 'business_id' => $this->business_id, 'language' => 'en',
            'allow_login' => 1, 'status' => 'active', 'user_type' => 'user']);
        $user->assignRole($role);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function newUser(string $name, array $extra): ?User
    {
        $this->post('/users', $extra + ['first_name' => $name, 'role' => $this->role->id, 'is_active' => 'active', 'allow_login' => 1,
            'username' => 'u'.uniqid(), 'password' => 'secret123', 'max_sales_discount_percent' => '']);

        return User::where('business_id', $this->business_id)->where('first_name', $name)->first();
    }

    public function test_a_new_user_gets_only_the_managers_own_locations()
    {
        $this->assertNull($this->newUser('AllBranches', ['access_all_locations' => 'access_all_locations']));
        $this->assertNull($this->newUser('OtherBranch', ['location_permissions' => ['location.'.$this->other_location]]));

        $mine = $this->newUser('MyBranch', ['location_permissions' => ['location.'.$this->location_id]]);
        $this->assertNotNull($mine);
        $this->assertSame([$this->location_id], array_map('intval', $mine->permitted_locations($this->business_id)));

        // the form offers the manager's own location and no "all locations"
        $form = $this->get('/users/create')->assertOk()->getContent();
        $this->assertStringNotContainsString('name="access_all_locations"', $form);
        $this->assertStringNotContainsString('value="location.'.$this->other_location.'"', $form);
    }

    public function test_users_of_other_locations_are_out_of_reach()
    {
        $cashier_role = Role::where('name', 'Cashier#'.$this->business_id)->firstOrFail();
        $elsewhere = $this->makeUser('elsewhere_test', $cashier_role->name, ['location.'.$this->other_location]);
        $everywhere = $this->makeUser('everywhere_test', $cashier_role->name, ['access_all_locations']);

        $listed = collect($this->get('/users?draw=1&start=0&length=500', $this->ajax)->json('data'))->pluck('username')->map(fn ($u) => trim($u))->all();
        $this->assertNotContains('elsewhere_test', $listed);
        $this->assertNotContains('everywhere_test', $listed);
        $this->assertContains('branch_manager_test', $listed);

        foreach ([$elsewhere, $everywhere] as $user) {
            $this->get("/users/{$user->id}")->assertForbidden();
            $this->get("/users/{$user->id}/edit")->assertForbidden();
            $this->put("/users/{$user->id}", ['first_name' => 'Taken', 'role' => $cashier_role->id, 'is_active' => 'active', 'allow_login' => 1,
                'username' => $user->username, 'password' => 'taken-over', 'max_sales_discount_percent' => '']);
            $this->assertNotSame('Taken', $user->fresh()->first_name);
            $this->delete("/users/{$user->id}", [], $this->ajax)->assertJson(['success' => false]);
            $this->assertNotNull(User::find($user->id));
        }
    }

    public function test_roles_carry_only_the_managers_own_permissions()
    {
        // a role with more than the manager has: not given, not edited, not deleted
        $bigger = Role::create(['name' => 'Bigger#'.$this->business_id, 'business_id' => $this->business_id, 'guard_name' => 'web']);
        $bigger->givePermissionTo(['sell.view', 'purchase.view']);
        $this->assertNull($this->newUser('BiggerRole', ['role' => $bigger->id, 'location_permissions' => ['location.'.$this->location_id]]));
        $this->get("/roles/{$bigger->id}/edit")->assertForbidden();
        $this->put("/roles/{$bigger->id}", ['name' => 'Bigger', 'permissions' => ['sell.view']]);
        $this->assertTrue($bigger->fresh()->hasPermissionTo('purchase.view'));
        $this->delete("/roles/{$bigger->id}", [], $this->ajax)->assertJson(['success' => false]);
        $this->assertNotNull(Role::find($bigger->id));

        // a new role: refused with a permission the manager lacks, saved with their own
        $this->post('/roles', ['name' => 'Grabby', 'permissions' => ['sell.view', 'purchase.view']]);
        $this->assertSame(0, Role::where('name', 'Grabby#'.$this->business_id)->count());
        $this->post('/roles', ['name' => 'Seller', 'permissions' => ['sell.view', 'sell.create']]);
        $this->assertSame(['sell.create', 'sell.view'], Role::where('name', 'Seller#'.$this->business_id)->firstOrFail()
            ->permissions->pluck('name')->sort()->values()->all());
    }

    public function test_a_register_of_another_location_is_not_opened_or_closed()
    {
        $this->role->givePermissionTo(['view_cash_register', 'close_cash_register', 'register_report.view']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $cashier_role = Role::where('name', 'Cashier#'.$this->business_id)->firstOrFail();
        $cashier = $this->makeUser('branch2_cashier_test', $cashier_role->name, ['location.'.$this->other_location]);
        $register = DB::table('cash_registers')->insertGetId(['business_id' => $this->business_id, 'location_id' => $this->other_location,
            'user_id' => $cashier->id, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        $this->get("/cash-register/$register", $this->ajax)->assertForbidden();
        $this->get("/cash-register/close-register/$register", $this->ajax)->assertForbidden();
        $this->post('/cash-register/close-register', ['user_id' => $cashier->id, 'closing_amount' => '0'])->assertForbidden();
        $this->assertSame('open', DB::table('cash_registers')->where('id', $register)->value('status'));
    }

    public function test_the_edit_forms_open_and_offer_only_what_may_be_given()
    {
        $cashier = User::where('business_id', $this->business_id)->where('username', 'cashier')->firstOrFail();
        $cashier_role = $cashier->roles->first();

        // the admin's form offers every location and role
        $this->actingAs(User::findOrFail(1));
        $form = $this->get("/users/{$cashier->id}/edit")->assertOk()->getContent();
        $this->assertStringContainsString('name="access_all_locations"', $form);
        $this->get("/roles/{$cashier_role->id}/edit")->assertOk();

        // the manager's: their own location, the roles they may give, and the user's current role kept
        $this->actingAs($this->manager);
        $form = $this->get("/users/{$cashier->id}/edit")->assertOk()->getContent();
        $this->assertStringNotContainsString('name="access_all_locations"', $form);
        $this->assertStringContainsString('value="'.$cashier_role->id.'"', $form);
        $this->assertStringContainsString('value="'.$this->role->id.'"', $form);
        $bigger = Role::create(['name' => 'Bigger#'.$this->business_id, 'business_id' => $this->business_id, 'guard_name' => 'web']);
        $bigger->givePermissionTo(['purchase.view']);
        $this->assertStringNotContainsString('value="'.$bigger->id.'"', $this->get('/users/create')->getContent());
        $this->get("/roles/{$this->role->id}/edit")->assertOk();
    }
}
