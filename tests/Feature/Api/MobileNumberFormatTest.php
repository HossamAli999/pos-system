<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesMobileApi;
use Tests\TestCase;

/**
 * The app sends plain numbers (12.5); the portal's forms read numbers in the
 * business's own format, where 1.234,50 is as common as 1,234.50.
 */
class MobileNumberFormatTest extends TestCase
{
    use UsesMobileApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMobileApi();
        DB::table('currencies')->where('id', DB::table('business')->where('id', 1)->value('currency_id'))
            ->update(['thousand_separator' => '.', 'decimal_separator' => ',']);
    }

    public function test_amounts_keep_their_decimals_where_the_comma_is_the_decimal_separator()
    {
        $location = DB::table('business_locations')->where('business_id', 1)->value('id');

        $id = $this->api('POST', '/expenses', ['location_id' => $location, 'final_total' => 1012.5, 'payment' => ['amount' => 12.5, 'method' => 'cash']])
            ->assertCreated()->json('data.id');
        $this->assertEquals(1012.5, DB::table('transactions')->where('id', $id)->value('final_total'));
        $this->assertEquals(12.5, DB::table('transaction_payments')->where('transaction_id', $id)->value('amount'));

        $variation = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', 1)->where('p.type', 'single')->where('p.enable_stock', 1)->value('v.id');
        $supplier = DB::table('contacts')->where('business_id', 1)->where('type', 'supplier')->value('id');
        $purchase = $this->api('POST', '/purchases', ['contact_id' => $supplier, 'location_id' => $location, 'status' => 'received',
            'lines' => [['variation_id' => $variation, 'quantity' => 2.5, 'purchase_price' => 10.25]],
            'shipping_charges' => 1.5, 'payment' => ['amount' => 3.25, 'method' => 'cash']]);
        $purchase->assertCreated();
        $line = DB::table('purchase_lines')->where('transaction_id', $purchase->json('data.id'))->first();
        $this->assertEquals(2.5, $line->quantity);
        $this->assertEquals(10.25, $line->purchase_price);

        $this->assertEquals(3.25, DB::table('transaction_payments')->where('transaction_id', $line->transaction_id)->value('amount'));

        $this->api('POST', '/cash-register/open', ['location_id' => $location, 'amount' => 100.5])->assertOk()->assertJsonPath('data.cash_in_hand', 100.5);
        $customer = DB::table('contacts')->where('business_id', 1)->where('type', 'customer')->where('is_default', 0)->value('id');
        $sale = $this->api('POST', '/pos/sales', ['location_id' => $location, 'contact_id' => $customer, 'status' => 'quotation',
            'lines' => [['variation_id' => $variation, 'quantity' => 1.5, 'unit_price_inc_tax' => 1050.75, 'discount_amount' => 0.75]],
            'discount_amount' => 2.5])->assertOk()->json('data');
        $this->assertEquals(1572.5, $sale['final_total']);
        $this->assertEquals(1572.5, DB::table('transactions')->where('id', $sale['id'])->value('final_total'));
        $sell_line = DB::table('transaction_sell_lines')->where('transaction_id', $sale['id'])->first();
        $this->assertEquals(1.5, $sell_line->quantity);
        $this->assertEquals(1050, $sell_line->unit_price_inc_tax);

        $to = DB::table('business_locations')->where('business_id', 1)->where('id', '!=', $location)->value('id');
        if (empty($to)) {
            $copy = (array) DB::table('business_locations')->find($location);
            unset($copy['id']);
            $to = DB::table('business_locations')->insertGetId(['name' => 'Second', 'location_id' => 'BL-2'] + $copy);
        }
        $id = $this->api('POST', '/stock-transfers', ['location_id' => $location, 'transfer_location_id' => $to, 'status' => 'pending',
            'lines' => [['variation_id' => $variation, 'quantity' => 1.5]], 'shipping_charges' => 7.25])->assertCreated()->json('data.id');
        $this->assertEquals(7.25, DB::table('transactions')->where('id', $id)->value('shipping_charges'));
        $moved = DB::table('transaction_sell_lines')->where('transaction_id', $id)->first();
        $this->assertEquals(1.5, $moved->quantity);
        $this->assertLessThan(1000, (float) $moved->unit_price);

        $id = $this->api('POST', '/stock-adjustments', ['location_id' => $location, 'adjustment_type' => 'normal',
            'lines' => [['variation_id' => $variation, 'quantity' => 0.5]], 'total_amount_recovered' => 1.25])->assertCreated()->json('data.id');
        $this->assertEquals(1.25, DB::table('transactions')->where('id', $id)->value('total_amount_recovered'));
        $this->assertEquals(0.5, DB::table('stock_adjustment_lines')->where('transaction_id', $id)->value('quantity'));

        $unit = DB::table('units')->where('business_id', 1)->value('id');
        $product = $this->api('POST', '/products', ['name' => 'Comma', 'unit_id' => $unit, 'purchase_price' => 10.5, 'selling_price' => 15.75,
            'enable_stock' => true, 'alert_quantity' => 2.5])->assertCreated()->json('data.id');
        $saved = DB::table('variations')->where('product_id', $product)->first();
        $this->assertEquals(10.5, $saved->default_purchase_price);
        $this->assertEquals(15.75, $saved->sell_price_inc_tax);

        // a change of price alone keeps the alert quantity
        $this->api('PUT', '/products/'.$product, ['selling_price' => 16.25])->assertOk();
        $this->assertEquals(2.5, DB::table('products')->where('id', $product)->value('alert_quantity'));
        $this->assertEquals(16.25, DB::table('variations')->where('product_id', $product)->value('sell_price_inc_tax'));

        $this->api('POST', '/cash-register/close', ['closing_amount' => 100.5])->assertOk();
        $this->assertEquals(100.5, DB::table('cash_registers')->where('user_id', $this->user->id)->orderByDesc('id')->value('closing_amount'));

        $account = DB::table('accounts')->insertGetId(['business_id' => 1, 'name' => 'n', 'account_number' => 'n',
            'created_by' => $this->user->id, 'is_closed' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->api('POST', '/accounts/deposit', ['account_id' => $account, 'amount' => 99.95])->assertOk();
        $this->assertEquals(99.95, DB::table('account_transactions')->where('account_id', $account)->value('amount'));
    }
}
