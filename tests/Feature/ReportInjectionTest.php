<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Report filters that are written into the SQL text (location, contact,
 * date) must reach the database only as plain numbers and dates.
 */
class ReportInjectionTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        DB::listen(fn ($q) => $this->queries[] = $q->sql);
    }

    private function assertNoInjectedSql(): void
    {
        foreach ($this->queries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('sleep(', $sql);
        }
        $this->queries = [];
    }

    public function test_report_filters_cannot_carry_sql()
    {
        $bad = $this->location_id.' AND SLEEP(0)';
        $product_id = DB::table('products')->where('business_id', $this->business_id)->value('id');

        $this->get('/reports/product-stock-details?location_id='.urlencode($bad))->assertOk();
        $this->get('/reports/stock-details?product_id='.$product_id.'&location_id='.urlencode($bad), $this->ajax)->assertOk();
        $this->get('/reports/lot-report?location_id='.urlencode($bad), $this->ajax)->assertOk();
        $this->get('/reports/product-sell-grouped-report?location_id='.urlencode($bad), $this->ajax)->assertOk();
        $this->get('/reports/product-sell-grouped-by?group_by=category&location_id='.urlencode($bad), $this->ajax)->assertOk();
        $this->get('/reports/purchase-payment-report?supplier_id='.urlencode('1 OR SLEEP(0)'), $this->ajax)->assertOk();
        $this->get('/reports/sell-payment-report?supplier_id='.urlencode('1 OR SLEEP(0)'), $this->ajax)->assertOk();
        $this->assertNoInjectedSql();

        // the DataTables search box of "profit by product"
        $this->get('/reports/get-profit/product?draw=1&columns[0][data]=product&columns[0][name]=product&columns[0][searchable]=true&columns[0][orderable]=true&search[value]='.urlencode("x%' OR SLEEP(0) OR '%"), $this->ajax)
            ->assertOk()->assertJsonMissingPath('error');
        $this->assertNoInjectedSql();

        $this->get('/reports/get-stock-by-sell-price?start_date=2026-01-01&end_date='.urlencode("2026-12-31' OR SLEEP(0) OR '"), $this->ajax);
        $this->get('/reports/profit-loss?start_date=2026-01-01&end_date='.urlencode("2026-12-31' OR SLEEP(0) OR '"), $this->ajax);
        $this->assertNoInjectedSql();
    }

    public function test_fixing_a_stock_mismatch_writes_the_worked_out_stock()
    {
        $row = DB::table('variation_location_details as vld')
            ->join('products as p', 'p.id', '=', 'vld.product_id')
            ->where('p.business_id', $this->business_id)->where('vld.location_id', $this->location_id)
            ->where('p.enable_stock', 1)->select('vld.*')->first();
        $expected = app(\App\Utils\ProductUtil::class)
            ->getVariationStockMisMatch($this->business_id, $row->variation_id, $this->location_id)->first()->total_stock_calculated;

        $this->get('/reports/adjust-product-stock?location_id='.$this->location_id.'&variation_id='.$row->variation_id.'&stock=99999');

        $this->assertEquals((float) $expected, (float) DB::table('variation_location_details')->where('id', $row->id)->value('qty_available'));
    }
}
