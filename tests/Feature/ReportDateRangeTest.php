<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A report's date range takes in the whole of its last day: the pages send
 * dates (Y-m-d), and a sale at 15:00 on the end date belongs in it.
 */
class ReportDateRangeTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest'];

    public function test_reports_include_sales_made_later_on_the_end_date()
    {
        $this->setUpDemoBusiness();
        $day = '2026-06-15';
        $sale = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell')->where('status', 'final')
            ->whereExists(fn ($q) => $q->from('transaction_sell_lines')->whereColumn('transaction_id', 'transactions.id'))->value('id');
        // moved to 15:00 on a day of its own, with a total nothing else has
        DB::table('transactions')->where('business_id', $this->business_id)->whereDate('transaction_date', $day)->update(['transaction_date' => '2026-06-10 10:00:00']);
        DB::table('transactions')->where('id', $sale)->update(['transaction_date' => $day.' 15:00:00']);
        $invoice = DB::table('transactions')->where('id', $sale)->value('invoice_no');
        $product = DB::table('transaction_sell_lines')->where('transaction_id', $sale)->value('product_id');

        $range = 'start_date='.$day.'&end_date='.$day;
        $rows = fn ($url) => $this->get($url.(str_contains($url, '?') ? '&' : '?').$range, $this->ajax)->assertOk()->json('data');

        $this->assertNotEmpty(array_filter($rows('/reports/product-sell-report'), fn ($r) => str_contains(json_encode($r), $invoice)),
            'product sell report: the sale at 15:00 on the end date');
        $rows('/reports/product-sell-report-with-purchase'); // opens (its rows need a sale mapped to a purchase)
        $this->assertNotEmpty($rows('/reports/product-sell-grouped-report'), 'grouped product sell report');
        $this->assertNotEmpty(array_filter($rows('/reports/product-sell-grouped-by?group_by=category'), fn ($r) => (float) preg_replace('/[^0-9.]/', '', strip_tags($r['total_qty_sold'] ?? '0')) > 0),
            'product sell report by category');
        // only this sale falls on that day: a customer with invoices means it was counted
        $invoiced = array_filter($rows('/reports/customer-supplier'), fn ($r) => preg_match('/data-orig-value="([0-9.]+)"/', $r['total_invoice'] ?? '', $m) && (float) $m[1] > 0);
        $this->assertNotEmpty($invoiced, 'customer-supplier report: the sale at 15:00 on the end date');
    }
}
