<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The opening stock form of a product: adding, editing and the lines it may
 * touch.
 */
class OpeningStockTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function save(object $v, array $lines)
    {
        return $this->post('/opening-stock/save', [
            'product_id' => $v->product_id,
            'stocks' => [$this->location_id => [$v->variation_id => $lines]],
        ], $this->ajax);
    }

    private function openingLines(object $v)
    {
        return DB::table('purchase_lines as pl')->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->where('t.type', 'opening_stock')->where('t.location_id', $this->location_id)->where('pl.variation_id', $v->variation_id)
            ->select('pl.*', 't.final_total', 't.id as tid')->orderBy('pl.id')->get();
    }

    public function test_opening_stock_is_added_and_edited()
    {
        $v = $this->stockedVariation(0);
        // start from no opening stock lines of this variation here
        $existing = $this->openingLines($v);
        $before = $this->stock($v->variation_id);
        $keep = $existing->map(fn ($l) => ['purchase_line_id' => $l->id, 'quantity' => $l->quantity - $l->quantity_sold - $l->quantity_adjusted - $l->quantity_returned - $l->mfg_quantity_used, 'purchase_price' => $l->purchase_price])->values()->all();

        $this->save($v, array_merge($keep, [['quantity' => 5, 'purchase_price' => 4]]))->assertJson(['success' => 1]);
        $this->assertEqualsWithDelta($before + 5, $this->stock($v->variation_id), 0.0001);
        $new = $this->openingLines($v)->last();
        $this->assertEqualsWithDelta(5, (float) $new->quantity, 0.0001);

        $keep[] = ['purchase_line_id' => $new->id, 'quantity' => 3, 'purchase_price' => 4];
        $this->save($v, $keep)->assertJson(['success' => 1]);
        $this->assertEqualsWithDelta($before + 3, $this->stock($v->variation_id), 0.0001);
        $this->assertEqualsWithDelta(12, (float) DB::table('transactions')->find($new->tid)->final_total, 0.01);
    }

    public function test_negative_opening_stock_and_lines_of_other_documents_are_refused()
    {
        $v = $this->stockedVariation(0);
        $before = $this->stock($v->variation_id);

        $this->save($v, [['quantity' => -4, 'purchase_price' => 1]])->assertJson(['success' => 0]);

        // a purchase line that is not this product's opening stock
        $other = DB::table('purchase_lines as pl')->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->where('t.type', '!=', 'opening_stock')->select('pl.*')->first();
        $this->save($v, [['purchase_line_id' => $other->id, 'quantity' => 99, 'purchase_price' => 1]])->assertJson(['success' => 0]);
        $after = DB::table('purchase_lines')->find($other->id);
        $this->assertEquals($other->quantity, $after->quantity);
        $this->assertEquals($other->variation_id, $after->variation_id);

        // a variation of another product
        $foreign_variation = DB::table('variations')->where('product_id', '!=', $v->product_id)->value('id');
        $this->post('/opening-stock/save', ['product_id' => $v->product_id,
            'stocks' => [$this->location_id => [$foreign_variation => [['quantity' => 5, 'purchase_price' => 1]]]], ], $this->ajax)
            ->assertJson(['success' => 0]);

        $this->assertEqualsWithDelta($before, $this->stock($v->variation_id), 0.0001);
    }
}
