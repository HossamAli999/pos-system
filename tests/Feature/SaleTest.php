<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Sales through the POS endpoint, with the payload the POS screen sends.
 */
class SaleTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        $this->openCashRegister();
    }

    private function sell(object $v, float $qty, float $paid, array $extra = [])
    {
        $price = (float) $v->sell_price_inc_tax;

        return $this->post('/pos', array_merge([
            'location_id' => $this->location_id,
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->where('is_default', 1)->value('id'),
            'price_group' => 0,
            'sell_price_tax' => 'includes',
            'transaction_date' => $this->formDate(),
            'status' => 'final',
            'products' => [1 => [
                'product_type' => 'single',
                'product_id' => $v->product_id,
                'variation_id' => $v->variation_id,
                'enable_stock' => 1,
                'quantity' => $qty,
                'unit_price' => $price,
                'unit_price_inc_tax' => $price,
                'line_discount_type' => 'fixed',
                'line_discount_amount' => 0,
                'item_tax' => 0,
                'tax_id' => '',
                'product_unit_id' => $v->unit_id,
                'sub_unit_id' => $v->unit_id,
                'base_unit_multiplier' => 1,
            ]],
            'discount_type' => 'percentage',
            'discount_amount' => 0,
            'rp_redeemed' => 0,
            'rp_redeemed_amount' => 0,
            'tax_rate_id' => '',
            'tax_calculation_amount' => 0,
            'shipping_details' => '',
            'shipping_charges' => 0,
            'advance_balance' => 0,
            'sale_note' => '',
            'staff_note' => '',
            'final_total' => $price * $qty,
            'payment' => [
                ['amount' => $paid, 'method' => 'cash'],
                'change_return' => ['method' => 'cash'],
            ],
        ], $extra), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
    }

    public function test_a_paid_sale_reduces_stock_and_records_the_payment()
    {
        $v = $this->stockedVariation(3);
        $before = $this->stock($v->variation_id);
        $total = (float) $v->sell_price_inc_tax * 2;

        $this->sell($v, 2, $total)->assertOk()->assertJson(['success' => 1]);

        $sale = $this->latestTransaction('sell');
        $this->assertSame('final', $sale->status);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertEqualsWithDelta($total, (float) $sale->final_total, 0.01);
        $this->assertEqualsWithDelta($before - 2, $this->stock($v->variation_id), 0.0001);
        $this->assertEqualsWithDelta($total, (float) DB::table('transaction_payments')->where('transaction_id', $sale->id)->sum('amount'), 0.01);
        $this->assertSame(2.0, (float) DB::table('transaction_sell_lines')->where('transaction_id', $sale->id)->sum('quantity'));
    }

    public function test_a_part_payment_leaves_the_rest_due()
    {
        $v = $this->stockedVariation(1);
        $price = (float) $v->sell_price_inc_tax;

        $this->sell($v, 1, round($price / 2, 2))->assertOk()->assertJson(['success' => 1]);

        $this->assertSame('partial', $this->latestTransaction('sell')->payment_status);
    }

    public function test_a_draft_does_not_touch_stock()
    {
        $v = $this->stockedVariation(1);
        $before = $this->stock($v->variation_id);

        $this->sell($v, 1, 0, ['status' => 'draft'])->assertOk()->assertJson(['success' => 1]);

        $this->assertSame('draft', $this->latestTransaction('sell')->status);
        $this->assertEqualsWithDelta($before, $this->stock($v->variation_id), 0.0001);
    }

    public function test_a_draft_converted_to_an_invoice_becomes_a_final_sale()
    {
        $this->openCashRegister();
        $v = $this->stockedVariation(2);
        $before = $this->stock($v->variation_id);

        $this->sell($v, 1, 0, ['status' => 'draft'])->assertOk()->assertJson(['success' => 1]);
        $draft = $this->latestTransaction('sell');

        $this->get('/sells/convert-to-draft/'.$draft->id)->assertRedirect();

        $sale = \Illuminate\Support\Facades\DB::table('transactions')->find($draft->id);
        $this->assertSame('final', $sale->status);
        $this->assertNotEmpty($sale->invoice_no);
        $this->assertEqualsWithDelta($before - 1, $this->stock($v->variation_id), 0.0001);
    }

    public function test_selling_more_than_in_stock_is_refused()
    {
        $v = $this->stockedVariation(1);
        // the demo business doesn't allow overselling
        DB::table('business')->where('id', $this->business_id)->update(['pos_settings' => json_encode(['allow_overselling' => 0])]);
        $before = $this->stock($v->variation_id);
        $sales_before = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell')->count();

        $this->sell($v, $before + 1000, 0);

        $this->assertSame($sales_before, DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell')->count());
        $this->assertEqualsWithDelta($before, $this->stock($v->variation_id), 0.0001);
    }

    public function test_a_product_of_another_business_cannot_be_sold()
    {
        $foreign = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', '!=', $this->business_id)->where('p.type', 'single')
            ->select('v.id as variation_id', 'p.id as product_id', 'p.unit_id', 'v.sell_price_inc_tax')->first();
        if (empty($foreign)) {
            $this->markTestSkipped('Only one business has products.');
        }
        // even where overselling is allowed (so stock rules can't be what stops it)
        DB::table('business')->where('id', $this->business_id)->update(['pos_settings' => json_encode(['allow_overselling' => 1])]);
        $sales_before = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell')->count();

        $this->sell($foreign, 1, (float) $foreign->sell_price_inc_tax);

        $this->assertSame($sales_before, DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell')->count());
    }
}
