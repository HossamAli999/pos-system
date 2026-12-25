<?php

namespace Tests\Feature\Api;

use App\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesRecords;
use Tests\TestCase;

/** The app's reports: every one opens in every view, and says what the portal's page says. */
class MobileReportsTest extends TestCase
{
    use UsesRecords;

    private const ALL = 'start_date=2010-01-01&end_date=2030-12-31';

    public function test_every_report_opens_in_every_view()
    {
        config(['constants.enable_gst_report_india' => true]);
        DB::table('business')->where('id', 1)->update(['enable_product_expiry' => 1, 'enable_lot_number' => 1]);
        $reports = $this->api('GET', '/reports')->assertOk()->json('data');
        $this->assertGreaterThan(25, count($reports));
        foreach ($reports as $r) {
            $first = $this->api('GET', "/reports/show/{$r['key']}?".self::ALL);
            $this->assertSame(200, $first->status(), $r['key'].' '.substr($first->content(), 0, 300));
            $view = collect($first->json('report.filters'))->firstWhere('key', 'view');
            foreach ($view['options'] ?? [] as $o) {
                $res = $this->api('GET', "/reports/show/{$r['key']}?view={$o['id']}&".self::ALL);
                $this->assertSame(200, $res->status(), "{$r['key']} {$o['id']} ".substr($res->content(), 0, 300));
            }
            $found = $this->api('GET', "/reports/show/{$r['key']}?q=zz-nothing&location_id=1&".self::ALL);
            $this->assertSame(200, $found->status(), $r['key'].' search '.substr($found->content(), 0, 300));
            $this->assertSame([], $found->json('data'), $r['key']);
            foreach ($first->json('data') as $row) {
                $this->assertStringNotContainsString('<', $row['title'].$row['subtitle'], $r['key']);
            }
        }
    }

    public function test_figures_are_those_of_the_books()
    {
        $line = fn ($res, $label) => collect($res->json('summary'))->firstWhere('label', rtrim($label, ':'))['value'] ?? $this->fail(json_encode([$res->json('summary'), $res->json('meta')]));
        // the demo payments carry no business
        DB::statement('UPDATE transaction_payments p JOIN transactions t ON t.id = p.transaction_id SET p.business_id = t.business_id');
        $payments = $this->api('GET', '/reports/show/sell-payments?'.self::ALL)->assertOk();
        $paid = DB::table('transaction_payments as p')->join('transactions as t', 't.id', '=', 'p.transaction_id')->where('t.business_id', 1)->where('t.type', 'sell')->whereNull('p.parent_id')->sum('p.amount');
        $this->assertEqualsWithDelta($paid, $line($payments, __('sale.total')), 0.01);

        $sold = $this->api('GET', '/reports/show/product-sell?'.self::ALL)->assertOk();
        $lines = DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->where('t.business_id', 1)->where('t.type', 'sell')->where('t.status', 'final')
            ->whereNull('l.parent_sell_line_id')->sum(DB::raw('(l.quantity - l.quantity_returned) * l.unit_price_inc_tax'));
        $this->assertEqualsWithDelta($lines, $line($sold, __('sale.total')), 0.01);
        foreach (['grouped', 'category', 'brand'] as $view) {
            $this->assertEqualsWithDelta($lines, $line($this->api('GET', "/reports/show/product-sell?view=$view&".self::ALL), __('sale.total')), 0.01, $view);
        }

        $balance = $this->api('GET', '/reports/show/gl-trial-balance?'.self::ALL)->assertOk()->json('summary');
        $this->assertEqualsWithDelta($balance[0]['value'], $balance[1]['value'], 0.01);
        // the payment accounts' trial balance: what customers owe is a debit, what suppliers are owed a credit
        $trial = collect($this->api('GET', '/reports/show/trial-balance?'.self::ALL)->assertOk()->json('sections'))->keyBy('title');
        $this->assertContains(__('account.customer_due'), array_column($trial[__('account.debit')]['rows'], 'label'));
        $this->assertContains(__('account.supplier_due'), array_column($trial[__('account.credit')]['rows'], 'label'));
        $none = $this->api('GET', '/reports/show/sell-payments?start_date=2001-01-01&end_date=2001-01-31')->assertOk();
        $this->assertSame([], $none->json('data'));
    }

    public function test_only_what_the_user_may_see()
    {
        $user = User::create_user(['surname' => '', 'first_name' => 'Tax', 'username' => 'tax'.uniqid(), 'password' => '123456', 'business_id' => 1, 'allow_login' => 1, 'language' => 'en']);
        $user->forceFill(['business_id' => 1, 'allow_login' => 1])->save();
        $user->givePermissionTo('location.1', 'tax_report.view');
        $this->token = $user->createToken('test')->accessToken;
        $this->assertSame(['tax'], array_column($this->api('GET', '/reports')->assertOk()->json('data'), 'key'));
        $this->api('GET', '/reports/show/profit')->assertForbidden();
        $this->api('GET', '/reports/show/nothing')->assertForbidden();
        $this->api('GET', '/reports/show/tax?location_id='.$this->otherLocation())->assertForbidden();
    }
}
