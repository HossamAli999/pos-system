<?php

namespace Tests\Feature;

use App\CashRegister;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The cash register a cashier opens at the start of a shift: one open
 * register per user, at a location of their business, and a closing figure
 * (expected cash) that follows the sales, change and refunds made on it.
 */
class CashRegisterTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        // start from no open register for this user
        CashRegister::where('user_id', $this->user->id)->where('status', 'open')->update(['status' => 'close', 'closed_at' => now()]);
    }

    private function openRegister($amount = '100', $location_id = null)
    {
        return $this->post('/cash-register', ['amount' => $amount, 'location_id' => $location_id ?? $this->location_id]);
    }

    /** What the close-register form proposes as the cash in the drawer. */
    private function expectedCash(): float
    {
        $d = app(\App\Utils\CashRegisterUtil::class)->getRegisterDetails();

        return round($d->cash_in_hand + $d->total_cash - $d->total_cash_refund - $d->total_cash_expense, 2);
    }

    private function sell(object $v, float $qty, float $tendered, float $change)
    {
        $price = (float) $v->sell_price_inc_tax;

        return $this->post('/pos', [
            'location_id' => $this->location_id,
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->where('is_default', 1)->value('id'),
            'price_group' => 0, 'sell_price_tax' => 'includes', 'transaction_date' => $this->formDate(), 'status' => 'final',
            'products' => [1 => [
                'product_type' => 'single', 'product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'enable_stock' => 1,
                'quantity' => $qty, 'unit_price' => $price, 'unit_price_inc_tax' => $price, 'line_discount_type' => 'fixed',
                'line_discount_amount' => 0, 'item_tax' => 0, 'tax_id' => '', 'product_unit_id' => $v->unit_id,
                'sub_unit_id' => $v->unit_id, 'base_unit_multiplier' => 1,
            ]],
            'discount_type' => 'percentage', 'discount_amount' => 0, 'rp_redeemed' => 0, 'rp_redeemed_amount' => 0,
            'tax_rate_id' => '', 'tax_calculation_amount' => 0, 'shipping_details' => '', 'shipping_charges' => 0,
            'advance_balance' => 0, 'sale_note' => '', 'staff_note' => '', 'final_total' => $price * $qty,
            'change_return' => $change,
            'payment' => [['amount' => $tendered, 'method' => 'cash'], 'change_return' => ['method' => 'cash']],
        ], $this->ajax);
    }

    public function test_a_user_has_one_open_register_at_a_time()
    {
        $this->openRegister('100')->assertRedirect();
        $this->openRegister('250')->assertRedirect();

        $open = CashRegister::where('user_id', $this->user->id)->where('status', 'open')->get();
        $this->assertCount(1, $open);
        $this->assertEquals(100, $this->expectedCash(), 'the first opening amount stands');
    }

    public function test_a_register_opens_only_at_a_location_of_the_business()
    {
        $other_location = DB::table('business_locations')->where('business_id', '!=', $this->business_id)->value('id');
        if (empty($other_location)) {
            $this->markTestSkipped('Only one business in the demo data.');
        }

        $this->openRegister('100', $other_location);

        $this->assertSame(0, CashRegister::where('user_id', $this->user->id)->where('location_id', $other_location)->count());
    }

    public function test_a_negative_opening_amount_is_refused()
    {
        $this->openRegister('-50');

        $this->assertSame(0, CashRegister::where('user_id', $this->user->id)->where('status', 'open')->count());
    }

    public function test_cash_sales_net_of_change_add_to_the_expected_cash()
    {
        $this->openRegister('100');
        $v = $this->stockedVariation(2);
        $price = (float) $v->sell_price_inc_tax;

        $this->sell($v, 2, $price * 2 + 30, 30)->assertJson(['success' => 1]);

        $this->assertEquals(round(100 + $price * 2, 2), $this->expectedCash());
    }

    public function test_deleting_a_sale_takes_its_cash_out_of_the_open_register()
    {
        $this->openRegister('100');
        $v = $this->stockedVariation(1);
        $this->sell($v, 1, (float) $v->sell_price_inc_tax, 0)->assertJson(['success' => 1]);
        $sale = $this->latestTransaction('sell');

        $this->delete('/pos/'.$sale->id, [], $this->ajax)->assertJson(['success' => true]);

        $this->assertEquals(100, $this->expectedCash());
    }

    public function test_a_payment_taken_later_on_a_sale_goes_into_the_drawer_and_follows_its_edits()
    {
        $this->openRegister('100');
        $v = $this->stockedVariation(1);
        $price = (float) $v->sell_price_inc_tax;
        $this->sell($v, 1, 0, 0)->assertJson(['success' => 1]);   // on credit
        $sale = $this->latestTransaction('sell');
        $this->assertEquals(100, $this->expectedCash());

        // the customer pays at the till
        $this->post('/payments', ['transaction_id' => $sale->id, 'amount' => 5, 'method' => 'cash', 'paid_on' => $this->formDate()])->assertRedirect();
        $this->assertEquals(105, $this->expectedCash());
        $payment = DB::table('transaction_payments')->where('transaction_id', $sale->id)->orderByDesc('id')->first();

        // corrected to 3
        $this->put('/payments/'.$payment->id, ['amount' => 3, 'method' => 'cash', 'paid_on' => $this->formDate()])->assertSessionHas('status.success', true);
        $this->assertEquals(103, $this->expectedCash());

        // paid by card after all: no cash in the drawer
        $this->put('/payments/'.$payment->id, ['amount' => 3, 'method' => 'card', 'paid_on' => $this->formDate()])->assertSessionHas('status.success', true);
        $this->assertEquals(100, $this->expectedCash());

        $this->delete('/payments/'.$payment->id, [], $this->ajax)->assertJson(['success' => true]);
        $this->assertEquals(100, $this->expectedCash());
        $this->assertGreaterThan(0, $price);
    }

    public function test_cash_paid_back_on_a_sell_return_leaves_the_drawer()
    {
        $this->openRegister('100');
        $v = $this->stockedVariation(2);
        $price = (float) $v->sell_price_inc_tax;
        $this->sell($v, 2, $price * 2, 0)->assertJson(['success' => 1]);
        $sale = $this->latestTransaction('sell');
        $line = DB::table('transaction_sell_lines')->where('transaction_id', $sale->id)->first();
        $this->assertEquals(round(100 + 2 * $price, 2), $this->expectedCash());

        $this->post('/sell-return', [
            'transaction_id' => $sale->id, 'transaction_date' => $this->formDate(),
            'products' => [['quantity' => 1, 'unit_price_inc_tax' => $line->unit_price_inc_tax, 'sell_line_id' => $line->id]],
            'discount_type' => 'percentage', 'discount_amount' => 0, 'tax_amount' => 0, 'tax_percent' => 0,
        ], $this->ajax)->assertJson(['success' => 1]);
        $return = DB::table('transactions')->where('return_parent_id', $sale->id)->first();

        $this->post('/payments', ['transaction_id' => $return->id, 'amount' => $return->final_total, 'method' => 'cash', 'paid_on' => $this->formDate()])->assertRedirect();
        $this->assertEquals(round(100 + 2 * $price - $return->final_total, 2), $this->expectedCash());
    }

    public function test_paying_a_customers_dues_at_once_goes_into_the_drawer()
    {
        $this->openRegister('100');
        $v = $this->stockedVariation(1);
        $this->sell($v, 1, 0, 0)->assertJson(['success' => 1]);   // on credit
        $sale = $this->latestTransaction('sell');

        $this->post('/payments/pay-contact-due', [
            'contact_id' => $sale->contact_id, 'amount' => 7, 'method' => 'cash', 'paid_on' => $this->formDate(), 'due_payment_type' => 'sell',
        ])->assertSessionHas('status.success', true);
        $this->assertEquals(107, $this->expectedCash());

        // by card: nothing in the drawer's cash
        $this->post('/payments/pay-contact-due', [
            'contact_id' => $sale->contact_id, 'amount' => 2, 'method' => 'card', 'paid_on' => $this->formDate(), 'due_payment_type' => 'sell',
        ])->assertSessionHas('status.success', true);
        $this->assertEquals(107, $this->expectedCash());

        // the cash payment deleted: out of the drawer again
        $parent = DB::table('transaction_payments')->where('payment_for', $sale->contact_id)->whereNull('transaction_id')
            ->where('method', 'cash')->where('amount', 7)->orderByDesc('id')->first();
        $this->delete('/payments/'.$parent->id, [], $this->ajax)->assertJson(['success' => true]);
        $this->assertEquals(100, $this->expectedCash());
    }

    public function test_an_expense_from_the_pos_popup_saves_without_an_open_register()
    {
        $category = DB::table('expense_categories')->where('business_id', $this->business_id)->value('id');
        $this->post('/expenses', [
            'location_id' => $this->location_id, 'ref_no' => '', 'transaction_date' => $this->formDate(),
            'final_total' => '12', 'expense_category_id' => $category, 'additional_notes' => 'register test',
            'payment' => [['amount' => '12', 'method' => 'cash', 'paid_on' => $this->formDate()]],
        ], $this->ajax)->assertJson(['success' => 1]);

        $this->assertNotNull(DB::table('transactions')->where('type', 'expense')->where('additional_notes', 'register test')->first());
    }

    public function test_closing_records_the_counted_cash_and_closes_the_register()
    {
        $this->openRegister('100');
        $register = CashRegister::where('user_id', $this->user->id)->where('status', 'open')->first();

        $this->post('/cash-register/close-register', [
            'user_id' => $this->user->id, 'closing_amount' => '95', 'total_card_slips' => 0, 'total_cheques' => 0, 'closing_note' => 'short 5',
        ])->assertSessionHas('status.success', 1);

        $register->refresh();
        $this->assertSame('close', $register->status);
        $this->assertEquals(95, (float) $register->closing_amount);
        $this->assertNotNull($register->closed_at);
    }
}
