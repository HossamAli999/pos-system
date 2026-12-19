<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Roles and users cannot reach past the business, and the rights to edit
 * roles and users do not make anyone an admin or a superadmin.
 */
class UserAndRoleTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function otherBusiness(): int
    {
        return (int) DB::table('business')->where('id', '!=', $this->business_id)->value('id');
    }

    /** The demo cashier, holding just the given permissions, as the acting user. */
    private function asManager(array $permissions): User
    {
        $manager = User::where('business_id', $this->business_id)->where('username', 'cashier')->first();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $manager->givePermissionTo($permissions);
        $this->actingAs($manager);
        session(['user.id' => $manager->id]);

        return $manager;
    }

    public function test_a_role_cannot_be_given_superadmin_or_another_business_ids()
    {
        $own_location = DB::table('business_locations')->where('business_id', $this->business_id)->value('id');
        $foreign_location = DB::table('business_locations')->where('business_id', $this->otherBusiness())->value('id');
        $own_group = DB::table('selling_price_groups')->insertGetId(['business_id' => $this->business_id, 'name' => 'Wholesale '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);

        $this->post('/roles', [
            'name' => 'Clerk '.($name = uniqid()),
            'permissions' => ['user.view', 'superadmin', 'location.'.$foreign_location, 'location.'.$own_location, 'Admin#'.$this->otherBusiness()],
            'spg_permissions' => ['selling_price_group.'.$own_group],
        ])->assertRedirect();

        $role = Role::where('name', 'Clerk '.$name.'#'.$this->business_id)->firstOrFail();
        $given = $role->permissions->pluck('name')->all();
        sort($given);
        $expected = ['location.'.$own_location, 'selling_price_group.'.$own_group, 'user.view'];
        sort($expected);
        $this->assertSame($expected, $given);
        $this->assertSame(0, DB::table('permissions')->where('name', 'superadmin')->count());
    }

    public function test_another_business_role_cannot_be_edited_or_assigned()
    {
        $foreign_role = Role::create(['name' => 'Clerk '.uniqid().'#'.$this->otherBusiness(), 'business_id' => $this->otherBusiness(), 'guard_name' => 'web', 'is_default' => 0]);
        $name = $foreign_role->name;

        $this->put('/roles/'.$foreign_role->id, ['name' => 'Taken', 'permissions' => ['user.view']])->assertRedirect();
        $this->assertSame($name, $foreign_role->fresh()->name);
        $this->assertSame(0, $foreign_role->fresh()->permissions()->count());

        $cashier = User::where('business_id', $this->business_id)->where('username', 'cashier')->first();
        $form = ['first_name' => 'C', 'is_active' => 'active', 'allow_login' => 1, 'username' => 'cashier', 'max_sales_discount_percent' => ''];
        $this->put('/users/'.$cashier->id, $form + ['role' => $foreign_role->id]);
        $this->assertFalse($cashier->fresh()->hasRole($name));

        // a role of this business still goes through
        $own_role = Role::create(['name' => 'Clerk '.uniqid().'#'.$this->business_id, 'business_id' => $this->business_id, 'guard_name' => 'web', 'is_default' => 0]);
        $this->put('/users/'.$cashier->id, $form + ['role' => $own_role->id]);
        $this->assertTrue($cashier->fresh()->hasRole($own_role->name));
    }

    public function test_editing_users_does_not_make_anyone_an_admin()
    {
        $admin_role = Role::where('name', 'Admin#'.$this->business_id)->firstOrFail();
        $admin = $this->user;
        $manager = $this->asManager(['user.update', 'user.create', 'user.delete']);

        // not their own account to Admin, not the admin's password, not the admin away
        $this->put('/users/'.$manager->id, ['first_name' => 'M', 'role' => $admin_role->id, 'is_active' => 'active', 'allow_login' => 1, 'username' => $manager->username, 'max_sales_discount_percent' => '']);
        $this->assertFalse($manager->fresh()->hasRole($admin_role->name));

        $hash = $admin->fresh()->password;
        $this->put('/users/'.$admin->id, ['first_name' => 'A', 'role' => $admin_role->id, 'is_active' => 'active', 'allow_login' => 1, 'username' => $admin->username, 'password' => 'taken-over', 'max_sales_discount_percent' => '']);
        $this->assertSame($hash, $admin->fresh()->password);

        $this->delete('/users/'.$admin->id, [], $this->ajax)->assertJson(['success' => false]);
        $this->assertNotNull(User::find($admin->id));

        // nor a new admin, nor one with a location of another business
        $foreign_location = DB::table('business_locations')->where('business_id', $this->otherBusiness())->value('id');
        $plain_role = Role::where('business_id', $this->business_id)->where('name', '!=', $admin_role->name)->value('id');
        $this->post('/users', ['first_name' => 'New', 'role' => $admin_role->id, 'is_active' => 'active', 'allow_login' => 1, 'username' => 'n'.uniqid(), 'password' => 'secret123']);
        $this->assertSame(0, User::where('first_name', 'New')->where('business_id', $this->business_id)->count());
        $this->post('/users', ['first_name' => 'Newer', 'role' => $plain_role, 'is_active' => 'active', 'allow_login' => 1, 'username' => 'n'.uniqid(), 'password' => 'secret123',
            'location_permissions' => ['location.'.$foreign_location, 'user.delete']]);
        $newer = User::where('first_name', 'Newer')->where('business_id', $this->business_id)->firstOrFail();
        $this->assertFalse($newer->hasPermissionTo('user.delete'));
        $this->assertSame(0, $newer->permissions()->where('name', 'location.'.$foreign_location)->count());
    }

    public function test_signing_in_as_another_user_needs_superadmin()
    {
        $other_user = User::where('business_id', $this->otherBusiness())->value('id');
        // not an install administrator (ADMINISTRATOR_USERNAMES), however their role is set up
        $manager = $this->asManager(['user.update']);

        $this->get('/sign-in-as-user/'.$other_user)->assertForbidden();
        // a leftover "previous user" in the session is a way back, not a pass to anyone
        $this->withSession(['previous_user_id' => $this->user->id])->get('/sign-in-as-user/'.$other_user)->assertForbidden();
        $this->assertSame($manager->id, auth()->id());
    }
}
