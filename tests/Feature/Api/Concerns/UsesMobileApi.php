<?php

namespace Tests\Feature\Api\Concerns;

use Illuminate\Support\Facades\DB;
use Laravel\Passport\ClientRepository;
use Tests\Feature\Concerns\UsesDemoBusiness;

/**
 * The mobile app's API as the app uses it: sign in as the demo admin for a
 * token, then call endpoints with it (and the app's language header).
 */
trait UsesMobileApi
{
    use UsesDemoBusiness;

    protected string $token = '';

    protected function setUpMobileApi(): void
    {
        $this->setUpDemoBusiness();
        if (! file_exists(storage_path('oauth-private.key'))) {
            $this->markTestSkipped('No Passport keys: run php artisan passport:keys.');
        }
        $client = app(ClientRepository::class)->createPersonalAccessGrantClient('Personal', 'users');
        // as in ApiAuthTest: the personal client shares the admin's id
        if (! DB::table('oauth_clients')->where('id', $this->user->id)->exists()) {
            DB::table('oauth_clients')->where('id', $client->id)->update(['id' => $this->user->id]);
        }
        $this->token = $this->signIn('admin', '123456');
    }

    protected function signIn(string $username, string $password): string
    {
        $this->app['auth']->forgetGuards();
        $response = $this->postJson('/api/v1/auth/login', ['username' => $username, 'password' => $password, 'device_name' => 'test']);
        $response->assertOk();

        return (string) $response->json('token');
    }

    protected function api(string $method, string $uri, array $data = [], string $lang = 'en')
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token)->withHeader('Accept-Language', $lang)->json($method, '/api/v1'.$uri, $data);
    }
}
