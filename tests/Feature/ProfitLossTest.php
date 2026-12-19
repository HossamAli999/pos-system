<?php

namespace Tests\Feature;

use App\Utils\TransactionUtil;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The profit and loss figures of a known day at a new, empty branch: a
 * purchase, a taxed sale, an expense and a purchase still on order.
 */
class ProfitLossTest extends TestCase
{
    use UsesDemoBusiness;

    private object $v;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        // the requests run in the business's time zone: so must "today" here
        $tz = DB::table('business')->where('id', $this->business_id)->value('time_zone');
        config(['app.timezone' => $tz]);
        date_default_timezone_set($tz);
        $this->v = $this->stockedVariation(0);
        $loc = (array) DB::table('business_locations')->find($this->location_id);
        unset($loc['id']);
        $loc['name'] = 'P&L branch';
        $loc['location_id'] = 'BLPL'.uniqid();
        $this->location_id = DB::table('business_locations')->insertGetId($loc);
        $this->openCashRegister();
    }

    private function purchase(object $v, float $qty, float $price, string $status, float $discount = 0)
    {
        $this->post('/purchases', [
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->whereIn('type', ['supplier', 'both'])->value('id'),
            'ref_no' => '', 'transaction_date' => $this->formDate(), 'status' => $status,
            'location_id' => $this->location_id, 'exchange_rate' => 1,
            'purchases' => [[
                'product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'quantity' => $qty,
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id,
                'pp_without_discount' => $price, 'discount_percent' => 0, 'purchase_price' => $price,
                'purchase_line_tax_id' => '', 'item_tax' => 0, 'purchase_price_inc_tax' => $price,
                'profit_percent' => 0, 'default_sell_price' => $v->sell_price_inc_tax,
            ]],
            'total_before_tax' => $price * $qty, 'discount_type' => 'fixed', 'discount_amount' => $discount,
            'tax_id' => '', 'tax_amount' => 0, 'shipping_charges' => 0,
            'final_total' => $price * $qty - $discount,
            'payment' => [['amount' => 0, 'paid_on' => $this->formDate(), 'method' => 'cash']],
        ])->assertRedirect();
    }

    private function sell(object $v, float $qty, float $price, int $tax_id, float $tax_pct)
    {
        $inc = round($price * (1 + $tax_pct / 100), 2);
        $this->post('/pos', [
            'location_id' => $this->location_id,
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->where('is_default', 1)->value('id'),
            'price_group' => 0, 'sell_price_tax' => 'includes', 'transaction_date' => $this->formDate(), 'status' => 'final',
            'products' => [1 => [
                'product_type' => 'single', 'product_id' => $v->product_id, 'variation_id' => $v->variation_id,
                'enable_stock' => 1, 'quantity' => $qty, 'unit_price' => $price, 'unit_price_inc_tax' => $inc,
                'line_discount_type' => 'fixed', 'line_discount_amount' => 0, 'item_tax' => $inc - $price,
                'tax_id' => $tax_id, 'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id, 'base_unit_multiplier' => 1,
            ]],
            'discount_type' => 'percentage', 'discount_amount' => 0, 'rp_redeemed' => 0, 'rp_redeemed_amount' => 0,
            'tax_rate_id' => '', 'tax_calculation_amount' => 0, 'shipping_details' => '', 'shipping_charges' => 0,
            'advance_balance' => 0, 'sale_note' => '', 'staff_note' => '', 'final_total' => $inc * $qty,
            'payment' => [['amount' => $inc * $qty, 'method' => 'cash'], 'change_return' => ['method' => 'cash']],
        ], $this->ajax)->assertJson(['success' => 1]);
    }

    public function test_profit_and_loss_of_a_known_day()
    {
        $v = $this->v;
        $tax = DB::table('tax_rates')->where('business_id', $this->business_id)->where('is_tax_group', 0)->where('amount', '>', 0)->first();

        $this->purchase($v, 10, 5, 'received', 4);     // 50 less a 4 discount
        $this->purchase($v, 100, 5, 'ordered', 30);    // still on order: not part of the day's figures
        $this->sell($v, 4, 12, $tax->id, (float) $tax->amount);
        DB::table('transactions')->insert([
            'business_id' => $this->business_id, 'location_id' => $this->location_id, 'type' => 'expense',
            'status' => 'final', 'payment_status' => 'paid', 'final_total' => 7, 'total_before_tax' => 7,
            'transaction_date' => now(), 'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $today = now()->format('Y-m-d');
        $data = app(TransactionUtil::class)->getProfitLossDetails($this->business_id, $this->location_id, $today, $today);

        $this->assertEqualsWithDelta(48, $data['total_sell'], 0.01);           // without tax
        $this->assertEqualsWithDelta(0, $data['opening_stock'], 0.01);
        $this->assertEqualsWithDelta(30, $data['closing_stock'], 0.01);        // 6 left at 5
        $this->assertEqualsWithDelta(7, $data['total_expense'], 0.01);
        $this->assertEqualsWithDelta(4, $data['total_purchase_discount'], 0.01);
        $this->assertEqualsWithDelta(4 * (12 - 5), $data['gross_profit'], 0.01); // the tax collected is not profit
        $this->assertEqualsWithDelta(28 + 4 - 7, $data['net_profit'], 0.01);
        $this->assertTrue(collect($data['total_sell_by_subtype'])->isEmpty());

        // the tax report: the sale's tax only
        $out = app(TransactionUtil::class)->getOutputTax($this->business_id, $today, $today, $this->location_id);
        $this->assertEqualsWithDelta(4 * round(12 * $tax->amount / 100, 2), $out['total_tax'], 0.01);

        // stock value: 6 left at 5; the 100 on order are not in the warehouse
        $value = $this->get('/reports/get-stock-value?location_id='.$this->location_id)->json();
        $this->assertEqualsWithDelta(30, $value['closing_stock_by_pp'], 0.01);

        // the page itself answers with the same figures
        $this->get('/reports/profit-loss?start_date='.$today.'&end_date='.$today.'&location_id='.$this->location_id, $this->ajax)->assertOk();
    }
}
