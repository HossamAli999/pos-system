<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Purchases, sell returns, stock adjustments and transfers: each must move
 * stock by exactly the quantity on the document, and only for this business.
 * Payloads mirror what the real forms post.
 */
class StockMovementTest extends TestCase
{
    use UsesDemoBusiness;

    private $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function supplierId()
    {
        return DB::table('contacts')->where('business_id', $this->business_id)->whereIn('type', ['supplier', 'both'])->value('id');
    }

    private function purchase(object $v, float $qty, string $status = 'received', $contact_id = null)
    {
        $price = (float) $v->default_purchase_price ?: 10;

        return $this->post('/purchases', [
            'contact_id' => $contact_id ?? $this->supplierId(),
            'ref_no' => '',
            'transaction_date' => $this->formDate(),
            'status' => $status,
            'location_id' => $this->location_id,
            'exchange_rate' => 1,
            'purchases' => [[
                'product_id' => $v->product_id,
                'variation_id' => $v->variation_id,
                'quantity' => $qty,
                'product_unit_id' => $v->unit_id,
                'sub_unit_id' => $v->unit_id,
                'pp_without_discount' => $price,
                'discount_percent' => 0,
                'purchase_price' => $price,
                'purchase_line_tax_id' => '',
                'item_tax' => 0,
                'purchase_price_inc_tax' => $price,
                'profit_percent' => 0,
                'default_sell_price' => $v->sell_price_inc_tax,
            ]],
            'total_before_tax' => $price * $qty,
            'discount_type' => '',
            'discount_amount' => 0,
            'tax_id' => '',
            'tax_amount' => 0,
            'shipping_charges' => 0,
            'final_total' => $price * $qty,
            'payment' => [['amount' => 0, 'paid_on' => $this->formDate(), 'method' => 'cash']],
        ]);
    }

    public function test_a_received_purchase_adds_stock()
    {
        $v = $this->stockedVariation(0);
        $before = $this->stock($v->variation_id);

        $this->purchase($v, 7)->assertRedirect();

        $p = $this->latestTransaction('purchase');
        $this->assertSame('received', $p->status);
        $this->assertSame('due', $p->payment_status);
        $this->assertEqualsWithDelta($before + 7, $this->stock($v->variation_id), 0.0001);
    }

    public function test_an_ordered_purchase_does_not_add_stock_yet()
    {
        $v = $this->stockedVariation(0);
        $before = $this->stock($v->variation_id);

        $this->purchase($v, 7, 'ordered')->assertRedirect();

        $this->assertSame('ordered', $this->latestTransaction('purchase')->status);
        $this->assertEqualsWithDelta($before, $this->stock($v->variation_id), 0.0001);
    }

    public function test_a_purchase_from_another_business_supplier_is_refused()
    {
        $v = $this->stockedVariation(0);
        $foreign_supplier = DB::table('contacts')->where('business_id', '!=', $this->business_id)->value('id');
        $before = $this->stock($v->variation_id);
        $count = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'purchase')->count();

        $this->purchase($v, 3, 'received', $foreign_supplier);

        $this->assertSame($count, DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'purchase')->count());
        $this->assertEqualsWithDelta($before, $this->stock($v->variation_id), 0.0001);
    }

    public function test_a_stock_adjustment_removes_stock()
    {
        $v = $this->stockedVariation(2);
        $before = $this->stock($v->variation_id);

        $this->post('/stock-adjustments', [
            'location_id' => $this->location_id,
            'transaction_date' => $this->formDate(),
            'adjustment_type' => 'normal',
            'final_total' => $v->default_purchase_price * 2,
            'products' => [[
                'product_id' => $v->product_id,
                'variation_id' => $v->variation_id,
                'enable_stock' => 1,
                'quantity' => 2,
                'unit_price' => $v->default_purchase_price,
                'price' => $v->default_purchase_price * 2,
            ]],
            'total_amount_recovered' => 0,
            'additional_notes' => 'test',
        ])->assertRedirect();

        $this->assertNotNull($this->latestTransaction('stock_adjustment'));
        $this->assertEqualsWithDelta($before - 2, $this->stock($v->variation_id), 0.0001);
    }

    public function test_a_completed_transfer_moves_stock_between_locations()
    {
        $v = $this->stockedVariation(3);
        // a second branch of the same business
        $loc = (array) DB::table('business_locations')->find($this->location_id);
        unset($loc['id']);
        $loc['name'] = 'Second branch';
        $loc['location_id'] = 'BLTEST';
        $to = DB::table('business_locations')->insertGetId($loc);
        $from_before = $this->stock($v->variation_id);

        $this->post('/stock-transfers', [
            'transaction_date' => $this->formDate(),
            'status' => 'completed',
            'location_id' => $this->location_id,
            'transfer_location_id' => $to,
            'final_total' => $v->default_purchase_price * 3,
            'products' => [[
                'product_id' => $v->product_id,
                'variation_id' => $v->variation_id,
                'enable_stock' => 1,
                'quantity' => 3,
                'base_unit_multiplier' => 1,
                'product_unit_id' => $v->unit_id,
                'sub_unit_id' => $v->unit_id,
                'unit_price' => $v->default_purchase_price,
                'price' => $v->default_purchase_price * 3,
            ]],
            'shipping_charges' => 0,
        ])->assertRedirect();

        $this->assertEqualsWithDelta($from_before - 3, $this->stock($v->variation_id), 0.0001);
        $this->assertEqualsWithDelta(3, $this->stock($v->variation_id, $to), 0.0001);
    }

    public function test_a_sell_return_puts_stock_back()
    {
        $line = DB::table('transaction_sell_lines as l')
            ->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('t.business_id', $this->business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('p.enable_stock', 1)->where('p.type', 'single')->whereNull('l.parent_sell_line_id')
            ->where('l.quantity', '>=', 1)->where('l.quantity_returned', 0)
            ->select('l.id', 'l.transaction_id', 'l.variation_id', 'l.unit_price_inc_tax', 't.location_id')
            ->first();
        if (empty($line)) {
            $this->markTestSkipped('No returnable sale in the demo data.');
        }
        $before = $this->stock($line->variation_id, $line->location_id);

        $this->post('/sell-return', [
            'transaction_id' => $line->transaction_id,
            'transaction_date' => $this->formDate(),
            'products' => [['quantity' => 1, 'unit_price_inc_tax' => $line->unit_price_inc_tax, 'sell_line_id' => $line->id]],
            'discount_type' => 'percentage',
            'discount_amount' => 0,
            'tax_amount' => 0,
            'tax_percent' => 0,
        ], $this->ajax)->assertJson(['success' => 1]);

        $this->assertEqualsWithDelta(1, (float) DB::table('transaction_sell_lines')->where('id', $line->id)->value('quantity_returned'), 0.0001);
        $this->assertEqualsWithDelta($before + 1, $this->stock($line->variation_id, $line->location_id), 0.0001);
        $this->assertNotNull(DB::table('transactions')->where('return_parent_id', $line->transaction_id)->where('type', 'sell_return')->first());
    }

    public function test_reference_number_check_only_compares_the_same_document_type()
    {
        $supplier = $this->supplierId();
        $now = now();
        $base = ['business_id' => $this->business_id, 'location_id' => $this->location_id, 'contact_id' => $supplier,
            'ref_no' => 'REF-TYPE-TEST', 'transaction_date' => $now, 'created_by' => auth()->id(),
            'payment_status' => 'due', 'created_at' => $now, 'updated_at' => $now];
        $order_id = DB::table('transactions')->insertGetId($base + ['type' => 'purchase_order', 'status' => 'ordered']);
        DB::table('transactions')->insert($base + ['type' => 'purchase_return', 'status' => 'final']);

        $check = fn (array $extra) => trim($this->post('/purchases/check_ref_number', ['contact_id' => $supplier, 'ref_no' => 'REF-TYPE-TEST'] + $extra, $this->ajax)->getContent());

        // Editing the order: only the return shares its number, which is another numbering.
        $this->assertSame('true', $check(['type' => 'purchase_order', 'purchase_id' => $order_id]));
        // A new purchase order with the same number is a real duplicate.
        $this->assertSame('false', $check(['type' => 'purchase_order']));
        // A purchase may reuse it.
        $this->assertSame('true', $check(['type' => 'purchase']));
    }
}
