<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The daily recurring invoice and expense jobs: an item that came due while
 * the job did not run (a missed day) is still generated, and what they
 * generate reaches the ledger like a sale or expense made by hand.
 */
class RecurringJobsTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();

        $this->post('/accounting/chart-of-accounts-import-default')->assertRedirect();
        $business = \App\Business::find($this->business_id);
        $business->accounting_settings = ['enable_double_entry_accounting' => 1];
        $business->enabled_modules = array_values(array_unique(array_merge((array) $business->enabled_modules, ['subscription'])));
        $business->save();
    }

    /** A recurring transaction every 7 days, last generated 9 days ago: the job missed day 7. */
    private function recurring(string $type): int
    {
        $contact = DB::table('contacts')->where('business_id', $this->business_id)->where('type', $type == 'sell' ? 'customer' : 'supplier')->value('id');
        $id = DB::table('transactions')->insertGetId(['business_id' => $this->business_id, 'location_id' => $this->location_id,
            'type' => $type, 'status' => 'final', 'payment_status' => 'due', 'contact_id' => $contact, 'invoice_no' => 'RECUR-'.$type,
            'ref_no' => 'RECUR-'.$type, 'transaction_date' => now()->subDays(9), 'total_before_tax' => 25, 'tax_amount' => 0, 'final_total' => 25,
            'is_recurring' => 1, 'recur_interval' => 7, 'recur_interval_type' => 'days', 'recur_repetitions' => 0,
            'created_by' => 1, 'created_at' => now()->subDays(9), 'updated_at' => now()->subDays(9)]);
        if ($type == 'sell') {
            // a product without stock tracking, so the invoice is final and not a draft
            $variation = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
                ->where('p.business_id', $this->business_id)->where('p.type', 'single')->select('v.id', 'v.product_id')->first();
            DB::table('products')->where('id', $variation->product_id)->update(['enable_stock' => 0]);
            DB::table('transaction_sell_lines')->insert(['transaction_id' => $id, 'product_id' => $variation->product_id,
                'variation_id' => $variation->id, 'quantity' => 1, 'unit_price_before_discount' => 25, 'unit_price' => 25,
                'unit_price_inc_tax' => 25, 'item_tax' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function generated(int $parent): ?object
    {
        return DB::table('transactions')->where('recur_parent_id', $parent)->first();
    }

    private function posted(int $transaction_id): bool
    {
        return DB::table('journal_entries')->where('source_id', $transaction_id)->whereNull('deleted_at')->exists();
    }

    public function test_a_recurring_invoice_due_on_a_missed_day_is_generated_and_posted()
    {
        $parent = $this->recurring('sell');
        Artisan::call('pos:generateSubscriptionInvoices');

        $invoice = $this->generated($parent);
        $this->assertNotNull($invoice, 'the invoice due two days ago is generated');
        $this->assertSame('final', $invoice->status);
        $this->assertTrue($this->posted($invoice->id), 'the generated invoice is in the ledger');

        // run again the same day: nothing more
        Artisan::call('pos:generateSubscriptionInvoices');
        $this->assertSame(1, DB::table('transactions')->where('recur_parent_id', $parent)->count());
    }

    public function test_a_recurring_expense_due_on_a_missed_day_is_generated_and_posted()
    {
        $parent = $this->recurring('expense');
        Artisan::call('pos:generateRecurringExpense');

        $expense = $this->generated($parent);
        $this->assertNotNull($expense, 'the expense due two days ago is generated');
        $this->assertTrue($this->posted($expense->id), 'the generated expense is in the ledger');

        Artisan::call('pos:generateRecurringExpense');
        $this->assertSame(1, DB::table('transactions')->where('recur_parent_id', $parent)->count());
    }
}
