<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Money moves between open accounts of the same business, by an amount above
 * zero: a fund transfer or a deposit took any account id, so it could move
 * money into or out of another business's account.
 */
class AccountMovementTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private function account(int $business_id, string $name, int $closed = 0): int
    {
        return DB::table('accounts')->insertGetId(['business_id' => $business_id, 'name' => $name, 'account_number' => uniqid(),
            'is_closed' => $closed, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function moved(int ...$accounts): int
    {
        return DB::table('account_transactions')->whereIn('account_id', $accounts)->whereNull('deleted_at')->count();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    public function test_a_transfer_stays_between_two_open_accounts_of_this_business()
    {
        $other = (int) DB::table('business')->where('id', '!=', $this->business_id)->value('id');
        $mine = $this->account($this->business_id, 'Till');
        $bank = $this->account($this->business_id, 'Bank');
        $theirs = $this->account($other, 'Their bank');
        $closed = $this->account($this->business_id, 'Old', 1);
        $send = fn ($from, $to, $amount) => $this->post('/account/fund-transfer', ['from_account' => $from, 'to_account' => $to,
            'amount' => $amount, 'operation_date' => $this->formDate(), 'note' => 't']);

        $send($theirs, $mine, 500);
        $send($mine, $theirs, 500);
        $this->assertSame(0, $this->moved($theirs), 'another business account');
        $send($mine, $mine, 500);
        $send($mine, $bank, -500);
        $send($mine, $closed, 500);
        $this->assertSame(0, $this->moved($mine, $bank, $closed), 'same account, negative amount, closed account');

        $send($mine, $bank, 500);
        $this->assertSame(2, $this->moved($mine, $bank));
    }

    public function test_a_deposit_comes_only_from_this_business()
    {
        $other = (int) DB::table('business')->where('id', '!=', $this->business_id)->value('id');
        $mine = $this->account($this->business_id, 'Till');
        $theirs = $this->account($other, 'Their bank');

        $this->post('/account/deposit', ['account_id' => $mine, 'from_account' => $theirs, 'amount' => 300, 'operation_date' => $this->formDate()], $this->ajax)
            ->assertJson(['success' => false]);
        $this->post('/account/deposit', ['account_id' => $mine, 'amount' => -300, 'operation_date' => $this->formDate()], $this->ajax)
            ->assertJson(['success' => false]);
        $this->assertSame(0, $this->moved($mine, $theirs));

        $this->post('/account/deposit', ['account_id' => $mine, 'amount' => 300, 'operation_date' => $this->formDate()], $this->ajax)
            ->assertJson(['success' => true]);
    }

    public function test_editing_an_opening_balance_keeps_its_account()
    {
        $mine = $this->account($this->business_id, 'Till');
        $id = DB::table('account_transactions')->insertGetId(['account_id' => $mine, 'type' => 'credit', 'sub_type' => 'opening_balance',
            'amount' => 100, 'operation_date' => now(), 'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->post('/account/update-account-transaction/'.$id, ['amount' => 150, 'operation_date' => $this->formDate(), 'note' => ''], $this->ajax)
            ->assertJson(['success' => true]);
        $row = DB::table('account_transactions')->find($id);
        $this->assertEquals($mine, $row->account_id);
        $this->assertEqualsWithDelta(150, (float) $row->amount, 0.001);
    }
}
