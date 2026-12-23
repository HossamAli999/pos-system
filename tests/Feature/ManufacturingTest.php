<?php

namespace Tests\Feature;

use App\Utils\TransactionUtil;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The built-in manufacturing module. A product that is a raw material of a
 * bill of materials must not be deletable (bom_items cascades on product
 * delete). A bill of materials and a work order through to completion: the raw
 * materials leave stock at their cost and the finished goods come in at that
 * cost, so the stock value only moves from one to the other.
 */
class ManufacturingTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    /** Three stocked single products, each with enough stock on purchase lines. */
    private function materials(): array
    {
        // stocked single products, each with enough stock on purchase lines
        $v = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('variation_location_details as vld', 'vld.variation_id', '=', 'v.id')
            ->where('p.business_id', $this->business_id)->where('p.enable_stock', 1)->where('p.type', 'single')
            ->whereNull('p.expiry_period')->where(fn ($q) => $q->whereNull('p.enable_sr_no')->orWhere('p.enable_sr_no', 0))
            ->where('vld.location_id', $this->location_id)->where('vld.qty_available', '>=', 20)
            ->whereRaw('(SELECT COALESCE(SUM(pl.quantity - pl.quantity_sold - pl.quantity_adjusted - pl.quantity_returned - pl.mfg_quantity_used), 0) FROM purchase_lines pl JOIN transactions t ON t.id = pl.transaction_id WHERE pl.variation_id = v.id AND t.location_id = ? AND t.status = "received") >= 20', [$this->location_id])
            ->select('v.id as variation_id', 'p.id as product_id', 'v.default_purchase_price')
            ->orderBy('v.id')->limit(3)->get()->all();
        if (count($v) < 3) {
            $this->markTestSkipped('Needs three stocked products.');
        }

        return $v;
    }

    private function bom(object $product, array $items)
    {
        $this->post('/manufacturing/boms', [
            'product_id' => $product->product_id, 'variation_id' => $product->variation_id, 'output_quantity' => 1,
            'items' => array_map(fn ($i) => [
                'raw_material_product_id' => $i[0]->product_id, 'raw_material_variation_id' => $i[0]->variation_id,
                'quantity_required' => $i[1], 'wastage_percent' => $i[2] ?? 0,
            ], $items),
        ])->assertRedirect();

        return session('status');
    }

    private function stockValue(): float
    {
        // as of tomorrow: all the stock there is, whichever clock (server or business) dated the demo data
        return (float) app(TransactionUtil::class)->getOpeningClosingStock($this->business_id, now()->addDay()->format('Y-m-d'), $this->location_id);
    }

    public function test_a_work_order_moves_stock_and_value()
    {
        [$a, $b, $f] = $this->materials();
        $this->assertTrue($this->bom($f, [[$a, 2], [$b, 1, 50]])['success']);
        $bom_id = DB::table('bill_of_materials')->where('business_id', $this->business_id)->orderByDesc('id')->value('id');

        $this->post('/manufacturing/work-orders', ['location_id' => $this->location_id, 'bill_of_material_id' => $bom_id, 'planned_quantity' => 3])->assertRedirect();
        $wo = DB::table('work_orders')->where('business_id', $this->business_id)->orderByDesc('id')->first();

        $before = [$this->stock($a->variation_id), $this->stock($b->variation_id), $this->stock($f->variation_id)];
        $value_before = $this->stockValue();

        $this->post('/manufacturing/work-orders/'.$wo->id.'/complete', ['produced_quantity' => 3])->assertRedirect();
        $this->assertTrue(session('status')['success'], session('status')['msg'] ?? '');

        $this->assertEqualsWithDelta($before[0] - 6, $this->stock($a->variation_id), 0.001);
        $this->assertEqualsWithDelta($before[1] - 4.5, $this->stock($b->variation_id), 0.001);   // 3 + 50 % wastage
        $this->assertEqualsWithDelta($before[2] + 3, $this->stock($f->variation_id), 0.001);

        $wo = DB::table('work_orders')->find($wo->id);
        $this->assertSame('completed', $wo->status);
        $this->assertGreaterThan(0, (float) $wo->production_cost);

        // the materials were drawn from their purchase lines
        $drawn = DB::table('transaction_sell_lines as tsl')->join('transaction_sell_lines_purchase_lines as m', 'm.sell_line_id', '=', 'tsl.id')
            ->where('tsl.transaction_id', $wo->production_sell_id)->sum('m.quantity');
        $this->assertEqualsWithDelta(10.5, (float) $drawn, 0.001);

        // the finished goods carry the materials' cost
        $pl = DB::table('purchase_lines')->where('transaction_id', $wo->production_purchase_id)->first();
        $this->assertEqualsWithDelta((float) $wo->production_cost, (float) $pl->purchase_price * 3, 0.01);

        // so the stock value is the same: it only moved from materials to goods
        $this->assertEqualsWithDelta($value_before, $this->stockValue(), 0.05);

        // a finished order cannot be finished again
        $this->post('/manufacturing/work-orders/'.$wo->id.'/complete', ['produced_quantity' => 3]);
        $this->assertFalse(session('status')['success']);
        $this->assertEqualsWithDelta($before[2] + 3, $this->stock($f->variation_id), 0.001);
    }

    public function test_short_materials_and_bad_boms_are_refused()
    {
        [$a, $b, $f] = $this->materials();

        $this->assertFalse($this->bom($f, [[$f, 1]])['success']);          // itself
        $this->assertFalse($this->bom($f, [[$a, 0]])['success']);          // no quantity
        $this->assertFalse($this->bom($f, [[$a, 1, 150]])['success']);     // wastage over 100 %
        $this->assertFalse($this->bom($f, [])['success']);                 // no materials
        $other = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', '!=', $this->business_id)->select('v.id as variation_id', 'p.id as product_id')->first();
        if ($other) {
            $this->assertFalse($this->bom($f, [[$other, 1]])['success']);  // another business's
        }

        // more than is in stock: nothing moves
        $this->assertTrue($this->bom($f, [[$a, 100000]])['success']);
        $bom_id = DB::table('bill_of_materials')->where('business_id', $this->business_id)->orderByDesc('id')->value('id');
        $this->post('/manufacturing/work-orders', ['location_id' => $this->location_id, 'bill_of_material_id' => $bom_id, 'planned_quantity' => 0])->assertRedirect();
        $this->assertFalse(session('status')['success']);
        $this->post('/manufacturing/work-orders', ['location_id' => $this->location_id, 'bill_of_material_id' => $bom_id, 'planned_quantity' => 1])->assertRedirect();
        $wo = DB::table('work_orders')->where('business_id', $this->business_id)->orderByDesc('id')->first();

        $before = $this->stock($a->variation_id);
        $this->post('/manufacturing/work-orders/'.$wo->id.'/complete', ['produced_quantity' => 1]);
        $this->assertFalse(session('status')['success']);
        $this->assertEqualsWithDelta($before, $this->stock($a->variation_id), 0.001);
        $this->assertNotSame('completed', DB::table('work_orders')->where('id', $wo->id)->value('status'));
    }

    public function test_a_raw_material_of_a_bill_of_materials_cannot_be_deleted()
    {
        //a product with no purchase/opening stock lines, so nothing else blocks the delete
        $raw = DB::table('products')
            ->where('business_id', $this->business_id)
            ->whereNotIn('id', DB::table('purchase_lines')->select('product_id'))
            ->first();
        if (empty($raw)) {
            $this->markTestSkipped('No product without stock lines in the demo data.');
        }
        $output = DB::table('products')->where('business_id', $this->business_id)->where('id', '!=', $raw->id)->first();

        $bom_id = DB::table('bill_of_materials')->insertGetId([
            'business_id' => $this->business_id,
            'product_id' => $output->id,
            'variation_id' => DB::table('variations')->where('product_id', $output->id)->value('id'),
            'output_quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('bom_items')->insert([
            'bill_of_material_id' => $bom_id,
            'raw_material_product_id' => $raw->id,
            'raw_material_variation_id' => DB::table('variations')->where('product_id', $raw->id)->value('id'),
            'quantity_required' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->delete('/products/'.$raw->id, [], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['success' => false, 'msg' => __('manufacturing.used_as_raw_material')]);

        $this->assertDatabaseHas('products', ['id' => $raw->id]);
        $this->assertDatabaseHas('bom_items', ['bill_of_material_id' => $bom_id, 'raw_material_product_id' => $raw->id]);
    }
}
