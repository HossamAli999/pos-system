<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A van trip from load-out to approval: the stock moved, its value, the sales
 * on the van, the counted return and the shortage.
 */
class VanSalesTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private object $vehicle;

    private object $a;

    private object $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        $this->a = $this->stockedVariation(10);
        $this->b = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('variation_location_details as vld', 'vld.variation_id', '=', 'v.id')
            ->where('p.business_id', $this->business_id)->where('p.enable_stock', 1)->where('p.type', 'single')
            ->whereNull('p.expiry_period')->where(fn ($q) => $q->whereNull('p.enable_sr_no')->orWhere('p.enable_sr_no', 0))
            ->where('vld.location_id', $this->location_id)->where('vld.qty_available', '>=', 10)
            ->where('v.id', '!=', $this->a->variation_id)
            ->select('v.id as variation_id', 'p.id as product_id', 'p.unit_id', 'v.sell_price_inc_tax', 'v.default_purchase_price')
            ->first();
        if (empty($this->b)) {
            $this->markTestSkipped('Needs two stocked products.');
        }

        $this->post('/van-sales-vehicles', ['name' => 'Van T', 'plate_number' => 'T-1', 'notes' => ''], $this->ajax);
        $this->vehicle = DB::table('van_sales_vehicles')->where('business_id', $this->business_id)->orderByDesc('id')->first();
    }

    private function start(array $lines, array $extra = [])
    {
        $this->post('/van-sales-trips', array_merge([
            'van_sales_vehicle_id' => $this->vehicle->id, 'rep_id' => $this->user->id,
            'source_location_id' => $this->location_id, 'opening_cash' => 0,
            'products' => $lines,
        ], $extra))->assertRedirect();

        return session('status');
    }

    private function line(object $v, $qty): array
    {
        return ['product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'quantity' => $qty];
    }

    private function trip()
    {
        return DB::table('van_sales_trips')->where('van_sales_vehicle_id', $this->vehicle->id)->orderByDesc('id')->first();
    }

    private function sellOnVan(object $v, float $qty)
    {
        $price = (float) $v->sell_price_inc_tax;
        $this->post('/pos', [
            'location_id' => $this->vehicle->location_id,
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->where('is_default', 1)->value('id'),
            'price_group' => 0, 'sell_price_tax' => 'includes', 'transaction_date' => $this->formDate(), 'status' => 'final',
            'products' => [1 => [
                'product_type' => 'single', 'product_id' => $v->product_id, 'variation_id' => $v->variation_id,
                'enable_stock' => 1, 'quantity' => $qty, 'unit_price' => $price, 'unit_price_inc_tax' => $price,
                'line_discount_type' => 'fixed', 'line_discount_amount' => 0, 'item_tax' => 0, 'tax_id' => '',
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id, 'base_unit_multiplier' => 1,
            ]],
            'discount_type' => 'percentage', 'discount_amount' => 0, 'rp_redeemed' => 0, 'rp_redeemed_amount' => 0,
            'tax_rate_id' => '', 'tax_calculation_amount' => 0, 'shipping_details' => '', 'shipping_charges' => 0,
            'advance_balance' => 0, 'sale_note' => '', 'staff_note' => '', 'final_total' => $price * $qty,
            'payment' => [['amount' => $price * $qty, 'method' => 'cash'], 'change_return' => ['method' => 'cash']],
        ], $this->ajax)->assertJson(['success' => 1]);
    }

    public function test_a_whole_trip()
    {
        $a_before = $this->stock($this->a->variation_id);
        $b_before = $this->stock($this->b->variation_id);
        $van = $this->vehicle->location_id;

        $this->assertTrue($this->start([$this->line($this->a, 5), $this->line($this->b, 3)])['success']);
        $trip = $this->trip();
        $this->assertSame('out', $trip->status);
        $this->assertEqualsWithDelta(5, $this->stock($this->a->variation_id, $van), 0.001);
        $this->assertEqualsWithDelta($a_before - 5, $this->stock($this->a->variation_id), 0.001);

        // the van's stock is carried at what it cost, not at the sell price
        $pl = DB::table('purchase_lines as pl')->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->where('t.transfer_parent_id', $trip->transfer_out_id)->where('pl.variation_id', $this->a->variation_id)->first();
        $this->assertEqualsWithDelta((float) $this->a->default_purchase_price, (float) $pl->purchase_price, 0.001);

        // a second trip on the same van is refused while this one is out
        $this->assertFalse($this->start([$this->line($this->a, 1)])['success']);

        $this->sellOnVan($this->a, 2);
        $this->assertEquals($trip->id, DB::table('transactions')->where('type', 'sell')->orderByDesc('id')->value('van_sales_trip_id'));

        // returns: more than is on the van, or a product the van never carried, are refused
        $other = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')->where('p.business_id', $this->business_id)
            ->whereNotIn('v.id', [$this->a->variation_id, $this->b->variation_id])->select('v.id', 'v.product_id')->first();
        $this->post('/van-sales-trips/'.$trip->id.'/submit-for-approval', ['counted_cash' => 0, 'returns' => [
            ['product_id' => $this->a->product_id, 'variation_id' => $this->a->variation_id, 'qty_returned' => 4],
        ]]);
        $this->assertFalse(session('status')['success']);
        $this->post('/van-sales-trips/'.$trip->id.'/submit-for-approval', ['counted_cash' => 0, 'returns' => [
            ['product_id' => $other->product_id, 'variation_id' => $other->id, 'qty_returned' => 1],
        ]]);
        $this->assertFalse(session('status')['success']);
        $this->assertSame('out', $this->trip()->status);

        // 2 of the 3 left of A come back; nothing of B is counted
        $this->post('/van-sales-trips/'.$trip->id.'/submit-for-approval', ['counted_cash' => 50, 'returns' => [
            ['product_id' => $this->a->product_id, 'variation_id' => $this->a->variation_id, 'qty_returned' => 2],
            ['product_id' => $this->b->product_id, 'variation_id' => $this->b->variation_id, 'qty_returned' => 0],
        ]]);
        $this->assertTrue(session('status')['success']);

        $this->post('/van-sales-trips/'.$trip->id.'/approve', ['manager_note' => 'ok']);
        $this->assertTrue(session('status')['success']);
        $trip = $this->trip();
        $this->assertSame('closed', $trip->status);

        // the van is empty: what was not counted back is written off as a shortage
        $this->assertEqualsWithDelta(0, $this->stock($this->a->variation_id, $van), 0.001);
        $this->assertEqualsWithDelta(0, $this->stock($this->b->variation_id, $van), 0.001);
        $this->assertEqualsWithDelta($a_before - 5 + 2, $this->stock($this->a->variation_id), 0.001);
        $this->assertEqualsWithDelta($b_before - 3, $this->stock($this->b->variation_id), 0.001);

        $adj = DB::table('transactions')->where('type', 'stock_adjustment')->where('location_id', $van)->first();
        $this->assertNotNull($adj);
        $expected = 1 * (float) $this->a->default_purchase_price + 3 * (float) $this->b->default_purchase_price;
        $this->assertEqualsWithDelta($expected, (float) $adj->final_total, 0.01);
        // the written-off units leave the van's purchase lines, so stock value agrees
        $left = DB::table('purchase_lines as pl')->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->where('t.location_id', $van)->where('t.type', 'purchase_transfer')
            ->selectRaw('SUM(pl.quantity - pl.quantity_sold - pl.quantity_adjusted - pl.quantity_returned) as q')->value('q');
        $this->assertEqualsWithDelta(0, (float) $left, 0.001);

        $this->assertSame('close', DB::table('cash_registers')->where('id', $trip->cash_register_id)->value('status'));
    }

    public function test_a_trip_needs_real_quantities_and_a_different_source()
    {
        $this->assertFalse($this->start([$this->line($this->a, 0)])['success'] ?? false);
        $this->assertFalse($this->start([$this->line($this->a, -2)])['success'] ?? false);
        $this->assertFalse($this->start([$this->line($this->a, 1)], ['source_location_id' => $this->vehicle->location_id])['success']);
        // a variation paired with another product
        $this->assertFalse($this->start([['product_id' => $this->b->product_id, 'variation_id' => $this->a->variation_id, 'quantity' => 1]])['success']);
        $this->assertNull($this->trip());
    }
}
