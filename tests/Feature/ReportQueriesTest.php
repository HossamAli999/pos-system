<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Queries rewritten for speed (tests/tools/perf_probe.php): the stock report
 * sums per variation and location in grouped joins, the kitchen screen
 * shows only the last day's orders, list counts skip the per-row sums, and
 * product search boxes return a bounded list.
 */
class ReportQueriesTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function sale($variation, $qty, $date, $location_id = null): int
    {
        $id = DB::table('transactions')->insertGetId([
            'business_id' => $this->business_id, 'location_id' => $location_id ?? $this->location_id, 'type' => 'sell', 'status' => 'final',
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->where('type', 'customer')->value('id'),
            'invoice_no' => 'RQ-'.uniqid(), 'transaction_date' => $date, 'final_total' => 10, 'created_by' => $this->user->id,
            'payment_status' => 'due', 'created_at' => $date, 'updated_at' => $date,
        ]);
        DB::table('transaction_sell_lines')->insert([
            'transaction_id' => $id, 'product_id' => $variation->product_id, 'variation_id' => $variation->variation_id,
            'quantity' => $qty, 'unit_price' => 1, 'unit_price_inc_tax' => 1, 'unit_price_before_discount' => 1, 'item_tax' => 0,
            'created_at' => $date, 'updated_at' => $date,
        ]);

        return $id;
    }

    private function stockRow($variation, array $filters = [])
    {
        return app(\App\Utils\ProductUtil::class)->getProductStockDetails($this->business_id, $filters, '')
            ->get()
            ->first(fn ($r) => $r->variation_id == $variation->variation_id && $r->location_id == $this->location_id);
    }

    public function test_stock_report_counts_sales_of_the_variation_at_its_location()
    {
        $variation = $this->stockedVariation();
        $before = (float) $this->stockRow($variation)->total_sold;

        $this->sale($variation, 3, now());
        $this->sale($variation, 2, now()->subYear());
        // a sale at another location does not count here
        $other_location = DB::table('business_locations')->where('business_id', $this->business_id)->where('id', '!=', $this->location_id)->value('id');
        if ($other_location) {
            $this->sale($variation, 7, now(), $other_location);
        }

        $this->assertEquals($before + 5, (float) $this->stockRow($variation)->total_sold);
        $this->assertEquals($before + 5, (float) $this->stockRow($variation, ['product_id' => $variation->product_id])->total_sold);
        $this->assertEquals($before + 5, (float) $this->stockRow($variation, ['location_id' => $this->location_id])->total_sold);
    }

    public function test_kitchen_shows_only_the_last_days_orders()
    {
        $variation = $this->stockedVariation();
        $recent = $this->sale($variation, 1, now()->subHours(2));
        $old = $this->sale($variation, 1, now()->subDays(3));

        $ids = app(\App\Utils\RestaurantUtil::class)->getAllOrders($this->business_id, ['line_order_status' => 'received'])->pluck('id');

        $this->assertContains($recent, $ids);
        $this->assertNotContains($old, $ids);
    }

    private function datatable(string $uri, array $columns, array $params = []): array
    {
        $cols = array_map(fn ($c) => ['data' => $c[0], 'name' => $c[1], 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '']], $columns);

        return $this->getJson($uri.'?'.http_build_query($params + [
            'draw' => 1, 'start' => 0, 'length' => -1, 'columns' => $cols,
            'order' => [['column' => 0, 'dir' => 'asc']], 'search' => ['value' => ''],
        ]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json();
    }

    public function test_list_counts_match_the_rows()
    {
        $stock = $this->datatable('/reports/stock-report', [['sku', 'variations.sub_sku'], ['product', 'p.name']]);
        $this->assertGreaterThan(0, $stock['recordsTotal']);
        $this->assertSame($stock['recordsTotal'], count($stock['data']));
        $this->assertSame($stock['recordsTotal'], $stock['recordsFiltered']);

        $located = $this->datatable('/reports/stock-report', [['sku', 'variations.sub_sku']], ['location_id' => $this->location_id]);
        $this->assertSame($located['recordsTotal'], count($located['data']));

        $purchases = $this->datatable('/purchases', [['ref_no', 'transactions.ref_no']]);
        $this->assertSame(DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'purchase')->count(), $purchases['recordsTotal']);
        $this->assertSame($purchases['recordsTotal'], count($purchases['data']));

        $contacts = $this->datatable('/reports/customer-supplier', [['name', 'contacts.name']]);
        $this->assertSame($contacts['recordsTotal'], count($contacts['data']));
    }

    public function test_product_searches_are_bounded_and_put_an_exact_match_first()
    {
        $variation = $this->stockedVariation();
        $name = DB::table('products')->where('id', $variation->product_id)->value('name');
        $rows = [];
        foreach (range(1, 55) as $i) {
            $rows[] = ['name' => "Zz bulk $i", 'business_id' => $this->business_id, 'type' => 'single', 'unit_id' => DB::table('products')->where('id', $variation->product_id)->value('unit_id'),
                'enable_stock' => 1, 'sku' => 'ZZB'.$i, 'barcode_type' => 'C128', 'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('products')->insert($rows);
        foreach (DB::table('products')->where('business_id', $this->business_id)->where('name', 'like', 'Zz bulk%')->pluck('id') as $pid) {
            $pv = DB::table('product_variations')->insertGetId(['product_id' => $pid, 'name' => 'DUMMY', 'is_dummy' => 1]);
            DB::table('variations')->insert(['product_id' => $pid, 'product_variation_id' => $pv, 'name' => 'DUMMY', 'sub_sku' => 'ZZB'.$pid,
                'default_purchase_price' => 1, 'dpp_inc_tax' => 1, 'default_sell_price' => 1, 'sell_price_inc_tax' => 1, 'profit_percent' => 0]);
        }

        $found = $this->getJson('/purchases/get_products?term=Zz+bulk', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json();
        $this->assertCount(50, $found);

        $exact = $this->getJson('/purchases/get_products?check_enable_stock=false&term='.urlencode($name), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json();
        $this->assertSame($variation->product_id, $exact[0]['product_id']);
    }
}
