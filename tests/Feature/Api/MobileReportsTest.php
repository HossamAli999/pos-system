<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesMobileApi;
use Tests\TestCase;

/** The app's reports and payment accounts. */
class MobileReportsTest extends TestCase
{
    use UsesMobileApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMobileApi();
    }

    public function test_reports_answer_with_figures_for_the_period()
    {
        $start = now()->subYears(3)->format('Y-m-d');
        $end = now()->format('Y-m-d');

        $pl = $this->api('GET', '/reports/profit-loss', ['start_date' => $start, 'end_date' => $end])->assertOk()->json('data');
        $this->assertGreaterThan(0, $pl['total_sell']);
        $this->assertArrayHasKey('net_profit', $pl);
        $this->assertEquals($start, $pl['start_date']);
        // a bad date falls back to this month
        $this->api('GET', '/reports/profit-loss', ['start_date' => 'x'])->assertOk()->assertJsonPath('data.start_date', now()->startOfMonth()->format('Y-m-d'));

        $trending = $this->api('GET', '/reports/trending-products', ['start_date' => $start, 'end_date' => $end, 'limit' => 3])->assertOk()->json('data');
        $this->assertNotEmpty($trending);
        $this->assertLessThanOrEqual(3, count($trending));
        $this->assertGreaterThanOrEqual($trending[count($trending) - 1]['total_unit_sold'], $trending[0]['total_unit_sold']);

        $this->api('GET', '/reports/expenses', ['start_date' => $start, 'end_date' => $end])->assertOk()->assertJsonStructure(['data']);

        $stock = $this->api('GET', '/reports/stock', ['location_id' => 1])->assertOk();
        $this->assertGreaterThan(0, $stock->json('meta.total'));
        $this->assertGreaterThan(0, $stock->json('totals.by_price'));
        $this->api('GET', '/reports/stock', ['low_only' => 1])->assertOk();

        $foreign = DB::table('business_locations')->where('business_id', '!=', 1)->value('id');
        $this->api('GET', '/reports/profit-loss', ['location_id' => $foreign])->assertForbidden();
    }

    public function test_accounts_balances_statement_transfer_and_deposit()
    {
        $make = fn ($name) => DB::table('accounts')->insertGetId(['business_id' => 1, 'name' => $name, 'account_number' => $name,
            'created_by' => $this->user->id, 'is_closed' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $cash = $make('App cash');
        $bank = $make('App bank');

        $this->api('POST', '/accounts/deposit', ['account_id' => $cash, 'amount' => 500, 'note' => 'capital'])->assertOk();
        $list = collect($this->api('POST', '/accounts/transfer', ['from_account' => $cash, 'to_account' => $bank, 'amount' => 120])
            ->assertOk()->json('data'))->keyBy('id');
        $this->assertEquals(380, $list[$cash]['balance']);
        $this->assertEquals(120, $list[$bank]['balance']);

        $book = $this->api('GET', '/accounts/'.$cash)->assertOk();
        $this->assertEquals(380, $book->json('account.balance'));
        $this->assertSame('debit', $book->json('data.0.type'));
        $this->assertEquals(380, $book->json('data.0.balance'));
        $this->assertEquals(500, $book->json('data.1.balance'));

        // the same account on both sides, or another business's account, is refused
        $this->api('POST', '/accounts/transfer', ['from_account' => $cash, 'to_account' => $cash, 'amount' => 1])->assertStatus(422);
        $other = DB::table('accounts')->insertGetId(['business_id' => 2, 'name' => 'x', 'account_number' => 'x', 'created_by' => 1,
            'is_closed' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->api('POST', '/accounts/transfer', ['from_account' => $cash, 'to_account' => $other, 'amount' => 1])->assertNotFound();
        $this->api('GET', '/accounts/'.$other)->assertNotFound();
    }
}
