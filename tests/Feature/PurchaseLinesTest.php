<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A purchase's lines have a quantity above zero, no negative price, a
 * discount from 0 to 100%, this business's units and taxes, and an edit
 * changes only the purchase's own lines (any purchase line id was taken,
 * so another purchase's line, of any business, could be pulled in).
 */
class PurchaseLinesTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function form(object $v, array $line = []): array
    {
        $price = (float) $v->default_purchase_price ?: 10;

        return [
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->whereIn('type', ['supplier', 'both'])->value('id'),
            'ref_no' => '', 'transaction_date' => $this->formDate(), 'status' => 'received', 'location_id' => $this->location_id, 'exchange_rate' => 1,
            'purchases' => [$line + [
                'product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'quantity' => 2, 'product_unit_id' => $v->unit_id,
                'sub_unit_id' => $v->unit_id, 'pp_without_discount' => $price, 'discount_percent' => 0, 'purchase_price' => $price,
                'purchase_line_tax_id' => '', 'item_tax' => 0, 'purchase_price_inc_tax' => $price, 'profit_percent' => 0,
                'default_sell_price' => $v->sell_price_inc_tax,
            ]],
            'total_before_tax' => $price * 2, 'discount_type' => '', 'discount_amount' => 0, 'tax_id' => '', 'tax_amount' => 0,
            'shipping_charges' => 0, 'final_total' => $price * 2,
            'payment' => [['amount' => 0, 'paid_on' => $this->formDate(), 'method' => 'cash']],
        ];
    }

    private function purchases(): int
    {
        return DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'purchase')->count();
    }

    public function test_bad_lines_are_refused_and_the_form_keeps_them()
    {
        $v = $this->stockedVariation(0);
        $before = $this->purchases();
        $other = (int) DB::table('business')->where('id', '!=', $this->business_id)->value('id');

        $this->from('/purchases/create');
        foreach ([
            'a zero quantity' => ['quantity' => 0],
            'a negative quantity' => ['quantity' => -5],
            'a negative price' => ['purchase_price' => -10, 'purchase_price_inc_tax' => -10, 'pp_without_discount' => -10],
            'a 150% discount' => ['discount_percent' => 150],
            'another business unit' => ['sub_unit_id' => DB::table('units')->where('business_id', $other)->value('id') ?: $this->fail('no unit')],
            'another business tax' => ['purchase_line_tax_id' => DB::table('tax_rates')->insertGetId(['business_id' => $other, 'name' => 'Their VAT',
                'amount' => 0, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()])],
        ] as $case => $line) {
            $r = $this->post('/purchases', $this->form($v, $line));
            $this->assertStringEndsWith('/purchases/create', (string) $r->headers->get('Location'), $case.' '.json_encode(session('status')));
            $this->assertSame($before, $this->purchases(), $case);
        }
        $this->post('/purchases', $this->form($v, ['quantity' => -5]));
        $this->assertNotEmpty(session()->getOldInput('purchases'), 'the typed lines are kept');

        $this->post('/purchases', $this->form($v))->assertRedirect('/purchases');
        $this->assertSame($before + 1, $this->purchases());
    }

    public function test_an_edit_changes_only_the_purchase_own_lines()
    {
        $v = $this->stockedVariation(0);
        $this->post('/purchases', $this->form($v));
        $this->post('/purchases', $this->form($v));
        [$second, $first] = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'purchase')
            ->orderByDesc('id')->limit(2)->pluck('id')->all();
        $foreign_line = DB::table('purchase_lines')->where('transaction_id', $second)->value('id');

        $this->put('/purchases/'.$first, $this->form($v, ['purchase_line_id' => $foreign_line, 'quantity' => 9]) + ['_method' => 'PUT']);

        $this->assertEquals($second, DB::table('purchase_lines')->find($foreign_line)->transaction_id, 'the other purchase keeps its line');
        $this->assertEqualsWithDelta(2, (float) DB::table('purchase_lines')->find($foreign_line)->quantity, 0.0001);
    }
}
