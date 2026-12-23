<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A session that is already open ends as soon as its user may no longer log
 * in: user deactivated, login switched off, or the business deactivated.
 * The checks of a fresh login (LoginController::authenticated) and of the
 * API (User::canUseApi) hold for every request of an open session too.
 */
class SessionAccessTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function cashier(): User
    {
        return User::where('business_id', $this->business_id)->where('username', 'cashier')->firstOrFail();
    }

    public function test_an_open_session_ends_when_its_user_may_no_longer_log_in()
    {
        foreach ([
            'user deactivated' => fn ($u) => DB::table('users')->where('id', $u->id)->update(['status' => 'inactive']),
            'login switched off' => fn ($u) => DB::table('users')->where('id', $u->id)->update(['allow_login' => 0]),
            'business deactivated' => fn ($u) => DB::table('business')->where('id', $u->business_id)->update(['is_active' => 0]),
        ] as $case => $change) {
            DB::table('users')->where('username', 'cashier')->update(['status' => 'active', 'allow_login' => 1]);
            DB::table('business')->where('id', $this->business_id)->update(['is_active' => 1]);

            $this->actingAs($this->cashier());
            $this->get('/home')->assertOk();

            $change($this->cashier());
            // a list loading its rows: a 401 the page can act on, not a login page as data
            $this->actingAs($this->cashier()->fresh());
            $this->get('/sells', ['X-Requested-With' => 'XMLHttpRequest'])->assertStatus(401);
            $this->assertGuest();
            foreach (['/home', '/pos/create', '/sells'] as $page) {
                $this->actingAs($this->cashier()->fresh());
                $this->get($page)->assertRedirect('/login');
                $this->assertGuest();
            }
        }
    }
}
