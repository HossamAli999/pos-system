<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Queries rewritten for speed (tests/tools/perf_probe.php): the stock report
 * sums per variation and location in grouped joins, and the kitchen screen
 * shows only the last day's orders.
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
}
