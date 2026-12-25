<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesMobileApi;
use Tests\TestCase;

/**
 * Signing in from the mobile app, what the app gets to start with, and the
 * one-time links that open portal pages in its web view.
 */
class MobileAuthTest extends TestCase
{
    use UsesMobileApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMobileApi();
    }

    public function test_a_wrong_password_or_a_blocked_user_gets_no_token()
    {
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'wrong'])->assertStatus(422);

        DB::table('users')->where('id', $this->user->id)->update(['status' => 'inactive']);
        $this->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => '123456'])->assertStatus(403);
    }

    public function test_me_gives_the_business_formats_permissions_locations_and_the_portal_menu()
    {
        $me = $this->api('GET', '/me')->assertOk()->json();

        $this->assertSame($this->user->id, $me['user']['id']);
        $this->assertSame($this->business_id, $me['business']['id']);
        $this->assertArrayHasKey('symbol', $me['business']['currency']);
        $this->assertContains('*', $me['permissions'], 'the admin has every permission');
        $this->assertContains($this->location_id, array_column($me['locations'], 'id'));

        $paths = [];
        $walk = function ($items) use (&$walk, &$paths) {
            foreach ($items as $i) {
                $i['path'] && $paths[] = $i['path'];
                $walk($i['children']);
            }
        };
        $walk($me['menu']);
        $this->assertContains('/home', $paths);
        $this->assertContains('/pos/create', $paths);
        $this->assertGreaterThan(60, count($paths), 'the whole sidebar');
    }

    public function test_the_menu_follows_the_user_permissions()
    {
        $role = \Spatie\Permission\Models\Role::create(['name' => 'Cashier probe#'.$this->business_id, 'business_id' => $this->business_id, 'guard_name' => 'web']);
        $role->givePermissionTo(['sell.create', 'sell.view']);
        $cashier = \App\User::create_user(['surname' => '', 'first_name' => 'Cash', 'username' => 'cashprobe'.uniqid(), 'password' => '123456',
            'business_id' => $this->business_id, 'allow_login' => 1, 'language' => 'en']);
        $cashier->forceFill(['business_id' => $this->business_id, 'allow_login' => 1])->save();
        $cashier->assignRole($role->name);
        $cashier->givePermissionTo('location.'.$this->location_id);
        $this->token = $this->signIn($cashier->username, '123456');

        $titles = array_column($this->api('GET', '/me')->assertOk()->json('menu'), 'title');
        $this->assertNotContains('User Management', $titles);
        $this->assertNotContains('Settings', $titles);
    }

    public function test_a_web_link_signs_in_once_for_a_page_of_this_site()
    {
        $this->api('POST', '/auth/web-link', ['path' => 'https://evil.example/x'])->assertStatus(422);
        $this->api('POST', '/auth/web-link', ['path' => '//evil.example/x'])->assertStatus(422);

        $url = $this->api('POST', '/auth/web-link', ['path' => '/contacts?type=customer'])->assertOk()->json('url');
        $path = parse_url($url, PHP_URL_PATH);

        $this->app['auth']->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->get($path)->assertRedirect('/contacts?type=customer');
        $this->assertTrue(session('in_mobile_app'));
        $this->assertSame($this->user->id, auth()->guard('web')->id());

        $this->app['auth']->guard('web')->logout();
        $this->get($path)->assertForbidden();
    }

    public function test_logout_revokes_the_token()
    {
        $this->api('POST', '/auth/logout')->assertOk();
        $this->api('GET', '/me')->assertUnauthorized();
    }
}
