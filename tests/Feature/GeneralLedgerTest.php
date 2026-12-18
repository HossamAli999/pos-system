<?php

namespace Tests\Feature;

use App\Transaction;
use App\TransactionPayment;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The double-entry ledger follows the documents it posts from: each sale,
 * purchase, expense, return, adjustment and payment is posted once, an edit
 * replaces what was posted, and a deletion reverses it. Every check here is
 * on the net balance a document leaves in the ledger.
 */
class GeneralLedgerTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        $this->openCashRegister();

        // the business's own setup: default chart, then the ledger switched on
        $this->post('/accounting/chart-of-accounts-import-default')->assertRedirect();
        $business = \App\Business::find($this->business_id);
        $business->accounting_settings = ['enable_double_entry_accounting' => 1];
        $business->save();
    }

    private function mapped(string $key): int
    {
        return (int) DB::table('chart_of_account_mappings')->where('business_id', $this->business_id)->where('mapping_key', $key)->value('chart_of_account_id');
    }

    /**
     * Debit minus credit per mapping key, over every entry posted from the
     * transaction and its payments.
     */
    private function net(int $transaction_id, array $payment_ids = []): array
    {
        $payment_ids = array_merge($payment_ids, DB::table('transaction_payments')->where('transaction_id', $transaction_id)->pluck('id')->all());
        $lines = DB::table('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->whereNull('je.deleted_at')
            ->where(function ($q) use ($transaction_id, $payment_ids) {
                $q->where(fn ($w) => $w->where('je.source_type', Transaction::class)->where('je.source_id', $transaction_id))
                    ->orWhere(fn ($w) => $w->where('je.source_type', TransactionPayment::class)->whereIn('je.source_id', $payment_ids ?: [0]));
            })
            ->groupBy('jl.chart_of_account_id')
            ->selectRaw('jl.chart_of_account_id as account, SUM(jl.debit) - SUM(jl.credit) as net')
            ->pluck('net', 'account');

        $out = [];
        foreach (['accounts_receivable', 'sales_income', 'cogs_expense', 'inventory_asset', 'accounts_payable', 'expense_general', 'inventory_shrinkage_expense', 'cash_default'] as $key) {
            $out[$key] = round((float) ($lines[$this->mapped($key)] ?? 0), 2);
        }

        return $out;
    }

    private function sell(object $v, float $qty, float $paid)
    {
        $price = (float) $v->sell_price_inc_tax;

        return $this->post('/pos', [
            'location_id' => $this->location_id,
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->where('is_default', 1)->value('id'),
            'price_group' => 0, 'sell_price_tax' => 'includes', 'transaction_date' => $this->formDate(), 'status' => 'final',
            'products' => [1 => [
                'product_type' => 'single', 'product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'enable_stock' => 1,
                'quantity' => $qty, 'unit_price' => $price, 'unit_price_inc_tax' => $price, 'line_discount_type' => 'fixed',
                'line_discount_amount' => 0, 'item_tax' => 0, 'tax_id' => '', 'product_unit_id' => $v->unit_id,
                'sub_unit_id' => $v->unit_id, 'base_unit_multiplier' => 1,
            ]],
            'discount_type' => 'percentage', 'discount_amount' => 0, 'rp_redeemed' => 0, 'rp_redeemed_amount' => 0,
            'tax_rate_id' => '', 'tax_calculation_amount' => 0, 'shipping_details' => '', 'shipping_charges' => 0,
            'advance_balance' => 0, 'sale_note' => '', 'staff_note' => '', 'final_total' => $price * $qty,
            'payment' => [['amount' => $paid, 'method' => 'cash'], 'change_return' => ['method' => 'cash']],
        ], $this->ajax);
    }

    private function purchase(object $v, float $qty, string $status = 'received')
    {
        $price = (float) $v->default_purchase_price ?: 10;

        return $this->post('/purchases', [
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->whereIn('type', ['supplier', 'both'])->value('id'),
            'ref_no' => '', 'transaction_date' => $this->formDate(), 'status' => $status, 'location_id' => $this->location_id, 'exchange_rate' => 1,
            'purchases' => [[
                'product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'quantity' => $qty,
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id, 'pp_without_discount' => $price,
                'discount_percent' => 0, 'purchase_price' => $price, 'purchase_line_tax_id' => '', 'item_tax' => 0,
                'purchase_price_inc_tax' => $price, 'profit_percent' => 0, 'default_sell_price' => $v->sell_price_inc_tax,
            ]],
            'total_before_tax' => $price * $qty, 'discount_type' => '', 'discount_amount' => 0, 'tax_id' => '', 'tax_amount' => 0,
            'shipping_charges' => 0, 'final_total' => $price * $qty,
            'payment' => [['amount' => 0, 'paid_on' => $this->formDate(), 'method' => 'cash']],
        ]);
    }

    public function test_a_paid_sale_is_posted_once_with_its_cost_and_cash()
    {
        $v = $this->stockedVariation(2);
        $this->sell($v, 2, (float) $v->sell_price_inc_tax * 2)->assertJson(['success' => 1]);
        $sale = $this->latestTransaction('sell');

        $net = $this->net($sale->id);
        $this->assertEquals(-round($sale->final_total, 2), $net['sales_income'], 'revenue posted once');
        $this->assertEquals(0, $net['accounts_receivable'], 'paid in full: nothing left receivable');
        $this->assertEquals(round($sale->final_total, 2), $net['cash_default'], 'cash taken without a payment account');
        $this->assertGreaterThan(0, $net['cogs_expense']);
        $this->assertEquals(-$net['cogs_expense'], $net['inventory_asset']);
    }

    public function test_deleting_a_sale_reverses_everything_it_posted()
    {
        $v = $this->stockedVariation(1);
        $this->sell($v, 1, (float) $v->sell_price_inc_tax)->assertJson(['success' => 1]);
        $sale = $this->latestTransaction('sell');
        $payment_ids = DB::table('transaction_payments')->where('transaction_id', $sale->id)->pluck('id')->all();

        $this->delete('/pos/'.$sale->id, [], $this->ajax)->assertJson(['success' => true]);

        $this->assertSame(array_fill_keys(array_keys($this->net($sale->id, $payment_ids)), 0.0), $this->net($sale->id, $payment_ids));
    }

    public function test_a_sell_return_takes_back_revenue_and_cost()
    {
        $v = $this->stockedVariation(2);
        $this->sell($v, 2, 0)->assertJson(['success' => 1]);
        $sale = $this->latestTransaction('sell');
        $line = DB::table('transaction_sell_lines')->where('transaction_id', $sale->id)->first();
        $sold = $this->net($sale->id);

        $this->post('/sell-return', [
            'transaction_id' => $sale->id, 'transaction_date' => $this->formDate(),
            'products' => [['quantity' => 1, 'unit_price_inc_tax' => $line->unit_price_inc_tax, 'sell_line_id' => $line->id]],
            'discount_type' => 'percentage', 'discount_amount' => 0, 'tax_amount' => 0, 'tax_percent' => 0,
        ], $this->ajax)->assertJson(['success' => 1]);
        $return = DB::table('transactions')->where('return_parent_id', $sale->id)->where('type', 'sell_return')->first();

        $returned = $this->net($return->id);
        $this->assertEquals(round($return->final_total, 2), $returned['sales_income']);
        $this->assertEquals(-round($return->final_total, 2), $returned['accounts_receivable']);
        $this->assertEquals(round($sold['cogs_expense'] / 2, 2), -$returned['cogs_expense'], 'half the cost comes back');
        $this->assertEquals(-$returned['cogs_expense'], $returned['inventory_asset']);
    }

    public function test_an_edit_replaces_what_was_posted_and_a_repeat_changes_nothing()
    {
        $v = $this->stockedVariation(1);
        $this->sell($v, 1, 0)->assertJson(['success' => 1]);
        $sale = Transaction::find($this->latestTransaction('sell')->id);
        $entries = fn () => DB::table('journal_entries')->where('source_type', Transaction::class)->where('source_id', $sale->id)->count();
        $posted = $entries();

        // the same document again (a save with nothing changed) posts nothing
        event(new \App\Events\SellCreatedOrModified($sale));
        $this->assertSame($posted, $entries());

        // a new total: the old revenue entry is reversed and the new one posted
        $sale->final_total = $sale->final_total + 7;
        $sale->save();
        event(new \App\Events\SellCreatedOrModified($sale));
        $this->assertEquals(-round($sale->final_total, 2), $this->net($sale->id)['sales_income']);
        $this->assertEquals(round($sale->final_total, 2), $this->net($sale->id)['accounts_receivable']);
        $this->assertSame(1, DB::table('journal_entries')->where('source_type', Transaction::class)->where('source_id', $sale->id)->whereNotNull('reversal_of_id')->count(), 'only the changed entry is reversed');
    }

    public function test_a_purchase_is_posted_once_and_a_status_change_posts_it()
    {
        $v = $this->stockedVariation(0);
        $this->purchase($v, 3)->assertRedirect();
        $purchase = $this->latestTransaction('purchase');
        $this->assertEquals(round($purchase->final_total, 2), $this->net($purchase->id)['inventory_asset'], 'posted once');

        $this->purchase($v, 3, 'ordered')->assertRedirect();
        $ordered = $this->latestTransaction('purchase');
        $this->assertEquals(0, $this->net($ordered->id)['inventory_asset'], 'nothing received yet');

        $this->post('/purchases/update-status', ['purchase_id' => $ordered->id, 'status' => 'received'], $this->ajax)->assertJson(['success' => 1]);
        $this->assertEquals(round($ordered->final_total, 2), $this->net($ordered->id)['inventory_asset']);
        $this->assertEquals(-round($ordered->final_total, 2), $this->net($ordered->id)['accounts_payable']);
    }

    public function test_deleting_a_stock_adjustment_reverses_its_loss()
    {
        $v = $this->stockedVariation(2);
        $this->post('/stock-adjustments', [
            'location_id' => $this->location_id, 'transaction_date' => $this->formDate(), 'adjustment_type' => 'normal',
            'final_total' => $v->default_purchase_price * 2,
            'products' => [[
                'product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'enable_stock' => 1, 'quantity' => 2,
                'unit_price' => $v->default_purchase_price, 'price' => $v->default_purchase_price * 2,
            ]],
            'total_amount_recovered' => 0, 'additional_notes' => 'test',
        ])->assertRedirect();
        $adjustment = $this->latestTransaction('stock_adjustment');
        $this->assertEquals(round($adjustment->final_total, 2), $this->net($adjustment->id)['inventory_shrinkage_expense']);

        $this->delete('/stock-adjustments/'.$adjustment->id, [], $this->ajax)->assertJson(['success' => 1]);

        $this->assertEquals(0, $this->net($adjustment->id)['inventory_shrinkage_expense']);
        $this->assertEquals(0, $this->net($adjustment->id)['inventory_asset']);
    }

    public function test_editing_and_deleting_a_payment_follows_through_to_the_ledger()
    {
        $v = $this->stockedVariation(1);
        $this->sell($v, 1, 0)->assertJson(['success' => 1]);
        $sale = $this->latestTransaction('sell');

        $this->post('/payments', [
            'transaction_id' => $sale->id, 'amount' => 5, 'method' => 'cash', 'paid_on' => $this->formDate(),
        ])->assertRedirect();
        $payment = DB::table('transaction_payments')->where('transaction_id', $sale->id)->orderByDesc('id')->first();
        $this->assertEquals(5, $this->net($sale->id)['cash_default']);

        $this->put('/payments/'.$payment->id, ['amount' => 3, 'method' => 'cash', 'paid_on' => $this->formDate()])->assertSessionHas('status.success', true);
        $this->assertEquals(3, $this->net($sale->id)['cash_default']);
        $this->assertEquals(round($sale->final_total - 3, 2), $this->net($sale->id)['accounts_receivable']);

        $this->delete('/payments/'.$payment->id, [], $this->ajax)->assertJson(['success' => true]);
        $this->assertEquals(0, $this->net($sale->id, [$payment->id])['cash_default']);
        $this->assertEquals(round($sale->final_total, 2), $this->net($sale->id, [$payment->id])['accounts_receivable']);
    }

    public function test_the_manual_entry_form_refuses_lines_that_make_no_sense()
    {
        $cash = $this->mapped('cash_default');
        $sales = $this->mapped('sales_income');
        $before = DB::table('journal_entries')->where('entry_type', 'manual')->count();

        foreach ([
            'error_line_one_side' => [['chart_of_account_id' => $cash, 'debit' => '-50'], ['chart_of_account_id' => $sales, 'credit' => '-50']],
            'error_line_one_side ' => [['chart_of_account_id' => $cash, 'debit' => '50', 'credit' => '50'], ['chart_of_account_id' => $sales, 'debit' => '0']],
            'error_two_lines' => [['chart_of_account_id' => $cash, 'debit' => '50'], ['chart_of_account_id' => $sales, 'credit' => '']],
        ] as $error => $lines) {
            $this->post('/accounting/journal-entries', ['entry_date' => now()->toDateString(), 'narration' => 'x', 'lines' => $lines])
                ->assertSessionHas('status', ['success' => false, 'msg' => __('gl.'.trim($error))]);
        }
        $this->post('/accounting/journal-entries', ['entry_date' => '', 'lines' => [
            ['chart_of_account_id' => $cash, 'debit' => '50'], ['chart_of_account_id' => $sales, 'credit' => '50'],
        ]])->assertSessionHas('status', ['success' => false, 'msg' => __('gl.error_entry_date')]);

        $this->assertSame($before, DB::table('journal_entries')->where('entry_type', 'manual')->count());

        $this->post('/accounting/journal-entries', ['entry_date' => now()->toDateString(), 'narration' => 'ok', 'lines' => [
            ['chart_of_account_id' => $cash, 'debit' => '50'], ['chart_of_account_id' => $sales, 'credit' => '50'],
        ]])->assertSessionHas('status.success', true);
    }

    public function test_a_budget_compares_with_what_the_ledger_holds_for_each_month()
    {
        $expense = $this->mapped('expense_general');
        $cash = $this->mapped('cash_default');
        $year = (int) now()->format('Y');
        $util = app(\App\Utils\JournalUtil::class);
        $util->postEntry($this->business_id, [
            ['chart_of_account_id' => $expense, 'debit' => 120, 'credit' => 0],
            ['chart_of_account_id' => $cash, 'debit' => 0, 'credit' => 120],
        ], $year.'-03-10', 'manual');
        $util->postEntry($this->business_id, [
            ['chart_of_account_id' => $expense, 'debit' => 30, 'credit' => 0],
            ['chart_of_account_id' => $cash, 'debit' => 0, 'credit' => 30],
        ], ($year - 1).'-03-10', 'manual');

        $this->post('/budgets', ['name' => 'Test budget', 'fiscal_year' => $year, 'lines' => [
            ['chart_of_account_id' => $expense, 'period_month' => 13, 'budgeted_amount' => '100'],
        ]])->assertSessionHas('status', ['success' => false, 'msg' => __('budget.error_period_month')]);

        $budget = app(\App\Utils\BudgetUtil::class)->createBudget(['name' => 'Test budget', 'fiscal_year' => $year, 'lines' => [
            ['chart_of_account_id' => $expense, 'period_month' => 3, 'budgeted_amount' => 100],
            ['chart_of_account_id' => $expense, 'period_month' => 4, 'budgeted_amount' => 50],
        ]], $this->business_id, $this->user->id);
        $rows = collect(app(\App\Utils\BudgetUtil::class)->getBudgetVsActual($budget->id, $this->business_id))->keyBy('period_month');

        $this->assertEquals(120, $rows[3]['actual_amount'], 'March of this year only');
        $this->assertEquals(20, $rows[3]['variance']);
        $this->assertEquals(0, $rows[4]['actual_amount']);
    }

    public function test_an_entry_is_reversed_only_once()
    {
        $v = $this->stockedVariation(1);
        $this->sell($v, 1, 0)->assertJson(['success' => 1]);
        $entry_id = DB::table('journal_entries')->where('source_type', Transaction::class)
            ->where('source_id', $this->latestTransaction('sell')->id)->value('id');

        $this->post('/accounting/journal-entries/'.$entry_id.'/reverse')->assertSessionHas('status.success', true);
        $this->post('/accounting/journal-entries/'.$entry_id.'/reverse')->assertSessionHas('status.success', false);

        $this->assertSame(1, DB::table('journal_entries')->where('reversal_of_id', $entry_id)->count());
    }
}
