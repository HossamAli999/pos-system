<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * What a user account must be, checked on the server (the user form checked
 * it only in the browser), and the forgotten-password page.
 */
class UserAccountRulesTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function create(array $over): ?User
    {
        $role = DB::table('roles')->where('business_id', $this->business_id)->where('name', 'like', 'Cashier%')->value('id');
        $name = 'Rules'.uniqid();
        $this->post('/users', $over + ['first_name' => $name, 'role' => $role, 'is_active' => 'active', 'allow_login' => 1,
            'username' => 'r'.uniqid(), 'email' => uniqid().'@example.com', 'password' => 'secret123', 'confirm_password' => 'secret123',
            'max_sales_discount_percent' => '']);

        return User::where('first_name', $name)->first();
    }

    public function test_a_user_needs_a_free_username_and_email_and_a_real_password()
    {
        $this->assertNotNull($this->create([]), 'a valid user is created');

        $taken_email = User::whereNotNull('email')->where('email', '!=', '')->value('email');
        foreach ([
            'taken username' => ['username' => 'admin'],
            'taken email' => ['email' => $taken_email],
            'bad email' => ['email' => 'not-an-email'],
            'short password' => ['password' => '12', 'confirm_password' => '12'],
            'password mismatch' => ['confirm_password' => 'other123'],
        ] as $case => $over) {
            $this->assertNull($this->create($over), $case.' is refused');
            $this->assertSame(0, session('status')['success'] ?? null, $case);
        }
    }

    public function test_editing_a_user_cannot_take_another_users_email()
    {
        $user = $this->create([]);
        $other = User::where('id', '!=', $user->id)->whereNotNull('email')->where('email', '!=', '')->first();
        $this->put('/users/'.$user->id, ['first_name' => $user->first_name, 'email' => $other->email, 'role' => DB::table('model_has_roles')->where('model_id', $user->id)->value('role_id'),
            'is_active' => 'active', 'allow_login' => 1, 'max_sales_discount_percent' => '']);
        $this->assertNotSame($other->email, $user->fresh()->email);

        // keeping one's own email is fine
        $this->put('/users/'.$user->id, ['first_name' => 'Renamed', 'email' => $user->email, 'role' => DB::table('model_has_roles')->where('model_id', $user->id)->value('role_id'),
            'is_active' => 'active', 'allow_login' => 1, 'max_sales_discount_percent' => '']);
        $this->assertSame('Renamed', $user->fresh()->first_name);
    }

    public function test_the_forgotten_password_page_does_not_tell_which_emails_exist()
    {
        Notification::fake();
        auth()->logout();
        $known = User::where('username', 'admin')->value('email');
        $this->assertNotEmpty($known);

        $a = $this->from('/password/reset')->post('/password/email', ['email' => $known]);
        $b = $this->from('/password/reset')->post('/password/email', ['email' => 'nobody-'.uniqid().'@example.com']);

        $this->assertSame($a->status(), $b->status());
        $this->assertSame(session('status'), $a->getSession()->get('status') ?? session('status'));
        $this->assertFalse($b->getSession()->has('errors'), 'an unknown email is not reported as unknown');
        Notification::assertSentTo(User::where('username', 'admin')->first(), \Illuminate\Auth\Notifications\ResetPassword::class);
    }

    public function test_the_forgotten_password_page_does_not_fail_when_mail_cannot_be_sent()
    {
        auth()->logout();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 2]);
        $known = User::where('username', 'admin')->value('email');

        $this->from('/password/reset')->post('/password/email', ['email' => $known])
            ->assertRedirect('/password/reset')->assertSessionHas('status', __('passwords.sent'));
    }
}
