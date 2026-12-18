<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The REST API (routes/api.php) authenticates through Passport. These guard
 * the paths an upgrade can quietly break: personal tokens from Settings →
 * API tokens, and the password grant used by API clients created before
 * the Passport 13 upgrade (plain-text secrets, legacy columns).
 */
class ApiAuthTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        if (! file_exists(storage_path('oauth-private.key'))) {
            $this->markTestSkipped('No Passport keys: run php artisan passport:keys.');
        }
    }

    public function test_a_personal_token_from_settings_opens_the_api()
    {
        $client = app(ClientRepository::class)->createPersonalAccessGrantClient('Personal', 'users');
        // the usual production case: the admin is user 1 and so is the client
        if (! DB::table('oauth_clients')->where('id', $this->user->id)->exists()) {
            DB::table('oauth_clients')->where('id', $client->id)->update(['id' => $this->user->id]);
        }

        $this->post('/api-tokens', ['name' => 'test'])->assertSessionHas('new_api_token');
        $token = session('new_api_token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/products')->assertOk();
    }

    public function test_an_old_password_client_still_gets_a_token_after_the_upgrade_migration()
    {
        $secret = 'legacy-plain-secret-123';
        // same id as the user, as in the personal token test
        $id = DB::table('oauth_clients')->where('id', $this->user->id)->exists() ? null : $this->user->id;
        $id = DB::table('oauth_clients')->insertGetId([
            'id' => $id,
            'name' => 'Old app', 'secret' => $secret, 'provider' => 'users', 'redirect' => 'http://localhost',
            'personal_access_client' => 0, 'password_client' => 1, 'revoked' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        (require database_path('migrations/2026_12_08_000003_upgrade_oauth_clients_for_passport_13.php'))->up();
        $this->assertTrue(Hash::check($secret, DB::table('oauth_clients')->where('id', $id)->value('secret')));

        $response = $this->post('/oauth/token', [
            'grant_type' => 'password', 'client_id' => $id, 'client_secret' => $secret,
            'username' => 'admin', 'password' => '123456', 'scope' => '',
        ]);

        $response->assertOk()->assertJsonStructure(['access_token']);
        $this->app['auth']->forgetGuards();
        $this->withToken($response->json('access_token'))->getJson('/api/user')->assertOk()->assertJson(['username' => 'admin']);
    }

    private function apiUserWithoutPermissions(): \App\User
    {
        $role = Role::create(['name' => 'ApiNoPerm#'.$this->business_id, 'guard_name' => 'web', 'business_id' => $this->business_id, 'is_default' => 0]);
        $user = \App\User::create(['surname' => '', 'first_name' => 'Api', 'last_name' => 'NoPerm', 'username' => 'api_noperm',
            'email' => 'api_noperm@example.invalid', 'password' => bcrypt('secret-123'), 'business_id' => $this->business_id,
            'language' => 'en', 'allow_login' => 1, 'status' => 'active', 'user_type' => 'user', ]);
        $user->assignRole($role->name);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    public function test_every_endpoint_refuses_a_user_without_permissions()
    {
        Passport::actingAs($this->apiUserWithoutPermissions());

        foreach (['/api/v1/products', '/api/v1/products/1', '/api/v1/contacts', '/api/v1/contacts/1', '/api/v1/sells', '/api/v1/sells/1'] as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->postJson('/api/v1/contacts', ['type' => 'customer', 'name' => 'X', 'mobile' => '1'])->assertForbidden();
        $this->getJson('/api/user')->assertOk();
    }

    public function test_records_of_another_business_are_not_found()
    {
        Passport::actingAs($this->user);

        $other = fn ($table, $extra = []) => DB::table($table)->where('business_id', '!=', $this->business_id)->where($extra)->value('id');
        foreach (['products' => $other('products'), 'contacts' => $other('contacts'), 'sells' => $other('transactions', ['type' => 'sell'])] as $what => $id) {
            if ($id) {
                $this->getJson("/api/v1/{$what}/{$id}")->assertNotFound();
            }
        }

        $ids = collect($this->getJson('/api/v1/contacts?per_page=100')->assertOk()->json('data'))->pluck('id');
        $this->assertSame(0, DB::table('contacts')->whereIn('id', $ids)->where('business_id', '!=', $this->business_id)->count());
    }

    public function test_a_token_stops_working_once_the_user_is_deactivated()
    {
        $user = $this->apiUserWithoutPermissions();
        Passport::actingAs($user);
        $this->getJson('/api/user')->assertOk();

        foreach ([['status' => 'inactive'], ['allow_login' => 0]] as $change) {
            DB::table('users')->where('id', $user->id)->update($change);
            Passport::actingAs($user->fresh());
            $this->getJson('/api/user')->assertForbidden();
            DB::table('users')->where('id', $user->id)->update(['status' => 'active', 'allow_login' => 1]);
        }

        DB::table('business')->where('id', $this->business_id)->update(['is_active' => 0]);
        Passport::actingAs($user->fresh());
        $this->getJson('/api/user')->assertForbidden();
    }

    public function test_the_password_grant_refuses_a_user_who_cannot_log_in()
    {
        $user = $this->apiUserWithoutPermissions();
        DB::table('users')->where('id', $user->id)->update(['allow_login' => 0]);

        $this->assertNull((new \App\User)->findForPassport('api_noperm'));
        $this->assertNotNull((new \App\User)->findForPassport('admin'));
    }
}
