<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The public sign-up (business/register) creates a business and its owner
 * with no one signed in, so what it stores must be valid: a business with an
 * unknown time zone or currency could not open a single page afterwards.
 */
class BusinessRegistrationTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        config(['constants.allow_registration' => true]);
        auth()->logout();
    }

    private function form(array $over = []): array
    {
        return array_merge([
            'name' => 'Reg Test Shop', 'currency_id' => DB::table('currencies')->value('id'),
            'country' => 'Egypt', 'state' => 'Cairo', 'city' => 'Cairo', 'zip_code' => '11511', 'landmark' => 'Downtown',
            'time_zone' => 'Africa/Cairo', 'first_name' => 'Owner', 'username' => 'regtestowner', 'email' => 'regtest@example.com',
            'surname' => '', 'last_name' => '', 'password' => 'secret123', 'confirm_password' => 'secret123', 'fy_start_month' => 1, 'accounting_method' => 'fifo',
        ], $over);
    }

    public function test_a_valid_sign_up_creates_the_business_and_its_owner_can_work()
    {
        $this->post('/business/register', $this->form())->assertRedirect('login');
        $business = DB::table('business')->where('name', 'Reg Test Shop')->first();
        $this->assertNotNull($business);
        $this->assertSame('Africa/Cairo', $business->time_zone);

        $this->post('/login', ['username' => 'regtestowner', 'password' => 'secret123'])->assertRedirect();
        $this->get('/home')->assertOk();
    }

    public function test_invalid_values_are_refused_field_by_field_and_nothing_is_created()
    {
        $before = DB::table('business')->count();
        foreach ([
            'time_zone' => 'Mars/Olympus',
            'currency_id' => 999999,
            'fy_start_month' => 13,
            'accounting_method' => 'magic',
            'username' => 'admin',          // taken
            'password' => '12',             // too short
        ] as $field => $value) {
            $this->from('/business/register')->post('/business/register', $this->form([$field => $value]))
                ->assertRedirect('/business/register')->assertSessionHasErrors($field);
        }
        $this->assertSame($before, DB::table('business')->count());
    }

    public function test_the_messages_are_in_the_language_of_the_form()
    {
        $this->from('/business/register?lang=ar')->post('/business/register', $this->form(['username' => 'admin', 'language' => 'ar']))
            ->assertSessionHasErrors('username');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', session('errors')->first('username'));
    }
}
