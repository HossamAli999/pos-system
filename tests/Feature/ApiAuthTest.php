<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\ClientRepository;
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
}
