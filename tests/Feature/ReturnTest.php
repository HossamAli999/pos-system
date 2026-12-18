<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Sell returns and purchase returns (from a purchase and the combined
 * return): quantities, prices, stock, and records of other businesses.
 */
class ReturnTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function supplierId()
    {
        return DB::table('contacts')->where('business_id', $this->business_id)->whereIn('type', ['supplier', 'both'])->value('id');
    }

    /** A paid sale of $qty units; returns [sale, sell line, variation]. */
    private function sale(float $qty): array
    {
        $this->openCashRegister();
        $v = $this->stockedVariation($qty + 1);
        $price = (float) $v->sell_price_inc_tax;
        $this->post('/pos', [
            'location_id' => $this->location_id,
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
        ], $this->ajax)->assertOk();
        $sale = $this->latestTransaction('sell');
        $line = DB::table('transaction_sell_lines')->where('transaction_id', $sale->id)->first();

        return [$sale, $line, $v];
    }

    private function sellReturn(object $sale, object $line, $qty, $price = null)
    {
        return $this->post('/sell-return', [
            'transaction_id' => $sale->id,
            'transaction_date' => $this->formDate(),
            'products' => [['quantity' => $qty, 'unit_price_inc_tax' => $price ?? $line->unit_price_inc_tax, 'sell_line_id' => $line->id]],
            'discount_type' => 'percentage', 'discount_amount' => 0, 'tax_amount' => 0, 'tax_percent' => 0,
        ], $this->ajax);
    }

    private function returnOf(object $sale)
    {
        return DB::table('transactions')->where('return_parent_id', $sale->id)->first();
    }

    public function test_a_sell_return_can_be_edited_and_deleted_and_stock_follows()
    {
        [$sale, $line, $v] = $this->sale(3);
        $after_sale = $this->stock($v->variation_id);

        $this->sellReturn($sale, $line, 2)->assertJson(['success' => 1]);
        $this->assertEqualsWithDelta($after_sale + 2, $this->stock($v->variation_id), 0.0001);
        $return = $this->returnOf($sale);
        $this->assertEqualsWithDelta(2 * $line->unit_price_inc_tax, (float) $return->final_total, 0.01);

        $this->sellReturn($sale, $line, 1)->assertJson(['success' => 1]);
        $this->assertEqualsWithDelta($after_sale + 1, $this->stock($v->variation_id), 0.0001);

        $this->delete('/sell-return/'.$return->id, [], $this->ajax)->assertJson(['success' => 1]);
        $this->assertEqualsWithDelta($after_sale, $this->stock($v->variation_id), 0.0001);
        $this->assertNull($this->returnOf($sale));
        $this->assertEquals(0, (float) DB::table('transaction_sell_lines')->find($line->id)->quantity_returned);
    }

    public function test_a_sell_return_cannot_exceed_what_was_sold_or_be_negative()
    {
        [$sale, $line, $v] = $this->sale(2);
        $after_sale = $this->stock($v->variation_id);

        $this->sellReturn($sale, $line, 5)->assertJson(['success' => 0]);
        $this->sellReturn($sale, $line, -1)->assertJson(['success' => 0]);

        $this->assertEqualsWithDelta($after_sale, $this->stock($v->variation_id), 0.0001);
        $this->assertNull($this->returnOf($sale));
    }

    public function test_a_sell_return_is_priced_from_the_invoice_not_the_form()
    {
        [$sale, $line] = $this->sale(2);

        $this->sellReturn($sale, $line, 1, 999999)->assertJson(['success' => 1]);
        $this->assertEqualsWithDelta((float) $line->unit_price_inc_tax, (float) $this->returnOf($sale)->final_total, 0.01);
    }

    public function test_a_sell_return_takes_only_lines_of_its_own_sale()
    {
        [$sale, $line] = $this->sale(2);
        [$other_sale, $other_line, $v] = $this->sale(2);
        $before = $this->stock($v->variation_id);

        // A line of another sale is ignored, not returned under this sale.
        $this->sellReturn($sale, $other_line, 1)->assertJson(['success' => 0]);
        $this->assertEqualsWithDelta($before, $this->stock($v->variation_id), 0.0001);
        $this->assertEquals(0, (float) DB::table('transaction_sell_lines')->find($other_line->id)->quantity_returned);

        // Only sales can be returned as sales.
        $purchase = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'purchase')->value('id');
        $this->post('/sell-return', ['transaction_id' => $purchase, 'transaction_date' => $this->formDate(),
            'products' => [['quantity' => 1, 'unit_price_inc_tax' => 1, 'sell_line_id' => $line->id]],
            'discount_type' => '', 'discount_amount' => 0, ], $this->ajax)->assertJson(['success' => 0]);
    }

    private function purchase(object $v, float $qty): object
    {
        $price = (float) $v->default_purchase_price ?: 10;
        $this->post('/purchases', [
            'contact_id' => $this->supplierId(), 'ref_no' => '', 'transaction_date' => $this->formDate(), 'status' => 'received',
            'location_id' => $this->location_id, 'exchange_rate' => 1,
            'purchases' => [[
                'product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'quantity' => $qty,
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id, 'pp_without_discount' => $price,
                'discount_percent' => 0, 'purchase_price' => $price, 'purchase_line_tax_id' => '', 'item_tax' => 0,
                'purchase_price_inc_tax' => $price, 'profit_percent' => 0, 'default_sell_price' => $v->sell_price_inc_tax,
            ]],
            'total_before_tax' => $price * $qty, 'discount_type' => '', 'discount_amount' => 0, 'tax_id' => '', 'tax_amount' => 0,
            'shipping_charges' => 0, 'final_total' => $price * $qty,
            'payment' => [['amount' => 0, 'paid_on' => $this->formDate(), 'method' => 'cash']],
        ])->assertRedirect();

        return $this->latestTransaction('purchase');
    }

    public function test_a_purchase_return_cannot_exceed_what_was_bought_or_be_negative()
    {
        $v = $this->stockedVariation(1);
        $purchase = $this->purchase($v, 3);
        $line = DB::table('purchase_lines')->where('transaction_id', $purchase->id)->first();
        $before = $this->stock($v->variation_id);

        $this->post('/purchase-return', ['transaction_id' => $purchase->id, 'returns' => [$line->id => 5], 'tax_amount' => 0]);
        $this->assertFalse((bool) session('status')['success']);
        $this->post('/purchase-return', ['transaction_id' => $purchase->id, 'returns' => [$line->id => -2], 'tax_amount' => 0]);
        $this->assertFalse((bool) session('status')['success']);
        $this->assertEqualsWithDelta($before, $this->stock($v->variation_id), 0.0001);

        $this->post('/purchase-return', ['transaction_id' => $purchase->id, 'returns' => [$line->id => 2], 'tax_amount' => 0]);
        $this->assertTrue((bool) session('status')['success']);
        $this->assertEqualsWithDelta($before - 2, $this->stock($v->variation_id), 0.0001);
        $return = DB::table('transactions')->where('return_parent_id', $purchase->id)->where('type', 'purchase_return')->first();
        $this->assertEqualsWithDelta(2 * $line->purchase_price_inc_tax, (float) $return->final_total, 0.01);

        $this->delete('/purchase-return/'.$return->id, [], $this->ajax)->assertJson(['success' => true]);
        $this->assertEqualsWithDelta($before, $this->stock($v->variation_id), 0.0001);
    }

    private function combined(array $products, array $extra = [])
    {
        return $this->post('/purchase-return/save', array_merge([
            'contact_id' => $this->supplierId(), 'location_id' => $this->location_id, 'ref_no' => '',
            'transaction_date' => $this->formDate(), 'tax_id' => '', 'tax_amount' => 0,
            'final_total' => array_sum(array_map(fn ($p) => $p['quantity'] * $p['unit_price'], $products)),
            'products' => $products,
        ], $extra));
    }

    public function test_a_combined_return_lowers_stock_and_can_be_edited()
    {
        $v = $this->stockedVariation(4);
        $before = $this->stock($v->variation_id);
        $row = ['product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'enable_stock' => 1, 'quantity' => 2, 'unit_price' => 10];

        $this->combined([$row]);
        $this->assertTrue((bool) session('status')['success']);
        $this->assertEqualsWithDelta($before - 2, $this->stock($v->variation_id), 0.0001);
        $return = $this->latestTransaction('purchase_return');
        $this->assertEqualsWithDelta(20, (float) $return->final_total, 0.01);
        $pl = DB::table('purchase_lines')->where('transaction_id', $return->id)->first();

        $this->post('/purchase-return/update', ['purchase_return_id' => $return->id, 'contact_id' => $this->supplierId(),
            'transaction_date' => $this->formDate(), 'tax_id' => '', 'tax_amount' => 0, 'final_total' => 10,
            'products' => [array_merge($row, ['quantity' => 1, 'purchase_line_id' => $pl->id])], ]);
        $this->assertTrue((bool) session('status')['success']);
        $this->assertEqualsWithDelta($before - 1, $this->stock($v->variation_id), 0.0001);
        $this->assertEqualsWithDelta(10, (float) DB::table('transactions')->find($return->id)->final_total, 0.01);
    }

    public function test_a_combined_return_refuses_bad_quantities_totals_and_other_business_records()
    {
        $v = $this->stockedVariation(2);
        $before = $this->stock($v->variation_id);
        $row = ['product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'enable_stock' => 1, 'quantity' => 1, 'unit_price' => 10];
        $count = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'purchase_return')->count();

        $this->combined([array_merge($row, ['quantity' => -3])]);
        $this->assertFalse((bool) session('status')['success']);
        $this->combined([array_merge($row, ['quantity' => $before + 100])]);
        $this->assertFalse((bool) session('status')['success']);

        $foreign_product = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', '!=', $this->business_id)->select('v.id as variation_id', 'p.id as product_id')->first();
        if ($foreign_product) {
            $this->combined([array_merge($row, (array) $foreign_product)]);
            $this->assertFalse((bool) session('status')['success']);
        }
        $foreign_location = DB::table('business_locations')->where('business_id', '!=', $this->business_id)->value('id');
        if ($foreign_location) {
            $this->combined([$row], ['location_id' => $foreign_location]);
            $this->assertFalse((bool) session('status')['success']);
        }
        $this->assertEqualsWithDelta($before, $this->stock($v->variation_id), 0.0001);
        $this->assertSame($count, DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'purchase_return')->count());

        // The total comes from the lines, not from the form.
        $this->combined([$row], ['final_total' => 999999]);
        $this->assertTrue((bool) session('status')['success']);
        $this->assertEqualsWithDelta(10, (float) $this->latestTransaction('purchase_return')->final_total, 0.01);
    }

    public function test_a_combined_return_cannot_take_a_line_of_another_document()
    {
        $v = $this->stockedVariation(2);
        $purchase = $this->purchase($v, 2);
        $foreign_line = DB::table('purchase_lines')->where('transaction_id', $purchase->id)->first();
        $row = ['product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'enable_stock' => 1, 'quantity' => 1, 'unit_price' => 10];
        $this->combined([$row]);
        $return = $this->latestTransaction('purchase_return');

        $this->post('/purchase-return/update', ['purchase_return_id' => $return->id, 'contact_id' => $this->supplierId(),
            'transaction_date' => $this->formDate(), 'tax_id' => '', 'tax_amount' => 0, 'final_total' => 10,
            'products' => [array_merge($row, ['purchase_line_id' => $foreign_line->id])], ]);
        $this->assertFalse((bool) session('status')['success']);
        $this->assertEquals($purchase->id, DB::table('purchase_lines')->find($foreign_line->id)->transaction_id);
    }
}
