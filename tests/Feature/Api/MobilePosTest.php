<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesMobileApi;
use Tests\TestCase;

/**
 * The app's daily flow through the API: register, dashboard, POS products,
 * a sale through the portal's own POS code, a payment on it and closing the
 * register.
 */
class MobilePosTest extends TestCase
{
    use UsesMobileApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMobileApi();
        // the admin starts without an open register
        DB::table('cash_registers')->where('user_id', $this->user->id)->where('status', 'open')->update(['status' => 'close']);
    }

    private function stockedVariation(): object
    {
        return DB::table('variations as v')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('product_locations as pl', fn ($j) => $j->on('pl.product_id', '=', 'p.id')->where('pl.location_id', 1))
            ->join('variation_location_details as vld', fn ($j) => $j->on('vld.variation_id', '=', 'v.id')->where('vld.location_id', 1))
            ->where('p.business_id', 1)->where('p.type', 'single')->where('p.enable_stock', 1)
            ->where('p.is_inactive', 0)->where('p.not_for_selling', 0)->whereNull('v.deleted_at')
            ->where('vld.qty_available', '>', 5)
            ->select('v.id', 'v.product_id', 'p.name', 'v.sell_price_inc_tax', 'vld.qty_available')
            ->first();
    }

    public function test_a_sale_from_the_app_runs_through_the_register_and_the_portal_pos()
    {
        $v = $this->stockedVariation();
        $this->assertNotNull($v, 'demo data has a stocked product at location 1');
        $walk_in = DB::table('contacts')->where('business_id', 1)->where('is_default', 1)->value('id');

        // no register: the app is told to open one first
        $this->api('GET', '/cash-register')->assertOk()->assertJsonPath('data', null);
        $sale = ['location_id' => 1, 'contact_id' => $walk_in, 'status' => 'final',
            'lines' => [['variation_id' => $v->id, 'quantity' => 2, 'unit_price_inc_tax' => (float) $v->sell_price_inc_tax]],
            'payments' => [['method' => 'cash', 'amount' => 1]]];
        $this->api('POST', '/pos/sales', $sale)->assertStatus(409);

        $this->api('POST', '/cash-register/open', ['location_id' => 1, 'amount' => 100])
            ->assertOk()->assertJsonPath('data.location_id', 1)->assertJsonPath('data.cash_in_hand', 100);

        // the product is listed with its price and stock at the location
        $found = collect($this->api('GET', '/pos/products', ['location_id' => 1, 'q' => $v->name])->assertOk()->json('data'))
            ->firstWhere('variation_id', $v->id);
        $this->assertNotNull($found);
        $this->assertEquals((float) $v->qty_available, $found['qty_available']);
        $this->api('GET', '/pos/settings', ['location_id' => 1])->assertOk()
            ->assertJsonPath('data.walk_in_customer.id', $walk_in)
            ->assertJsonFragment(['key' => 'cash']);

        // a final sale, paid 1 now
        $res = $this->api('POST', '/pos/sales', $sale)->assertOk();
        $id = $res->json('data.id');
        $this->assertNotEmpty($id);
        $total = round(2 * (float) $v->sell_price_inc_tax, 2);
        $t = DB::table('transactions')->find($id);
        $this->assertSame('final', $t->status);
        $this->assertEquals($total, round((float) $t->final_total, 2));
        $this->assertSame('partial', $t->payment_status);
        $this->assertEquals((float) $v->qty_available - 2,
            (float) DB::table('variation_location_details')->where('variation_id', $v->id)->where('location_id', 1)->value('qty_available'));

        $this->api('GET', '/sells/'.$id)->assertOk()
            ->assertJsonPath('data.lines.0.name', $v->name)
            ->assertJsonPath('data.total_paid', 1);
        $this->api('GET', '/sells', ['q' => $t->invoice_no])->assertOk()->assertJsonPath('data.0.id', $id);
        $this->api('GET', '/sells/'.$id.'/invoice')->assertOk()->assertJsonStructure(['data' => ['url']]);

        // the rest is paid from the app
        $this->api('POST', '/sells/'.$id.'/payments', ['amount' => $total - 1, 'method' => 'cash'])
            ->assertOk()->assertJsonPath('data.payment_status', 'paid');
        $this->api('POST', '/sells/'.$id.'/payments', ['amount' => 1, 'method' => 'cash'])->assertStatus(422);

        $register = $this->api('GET', '/cash-register')->assertOk()->json('data');
        $this->assertEquals(100 + $total, $register['expected_cash']);
        $this->api('GET', '/dashboard')->assertOk()->assertJsonStructure(['data' => ['total_sell', 'invoice_due', 'net', 'sales_last_30_days']]);

        $this->api('POST', '/cash-register/close', ['closing_amount' => $register['expected_cash']])
            ->assertOk()->assertJsonPath('data', null);
    }

    public function test_the_app_cannot_sell_another_business_product_or_at_a_location_it_may_not_use()
    {
        $this->api('POST', '/cash-register/open', ['location_id' => 1])->assertOk();
        $walk_in = DB::table('contacts')->where('business_id', 1)->where('is_default', 1)->value('id');
        $foreign = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', '!=', 1)->value('v.id');
        if ($foreign) {
            $this->api('POST', '/pos/sales', ['location_id' => 1, 'contact_id' => $walk_in, 'status' => 'final',
                'lines' => [['variation_id' => $foreign, 'quantity' => 1, 'unit_price_inc_tax' => 1]]])->assertStatus(422);
        }
        $foreign_location = DB::table('business_locations')->where('business_id', '!=', 1)->value('id');
        $this->api('GET', '/pos/products', ['location_id' => $foreign_location])->assertForbidden();
        $this->api('POST', '/pos/sales', ['location_id' => 1, 'contact_id' => $walk_in, 'status' => 'final', 'lines' => []])->assertStatus(422);
    }

    public function test_a_discounted_line_is_saved_as_the_portal_pos_saves_it()
    {
        $v = $this->stockedVariation();
        $tax = DB::table('tax_rates')->insertGetId(['business_id' => 1, 'name' => 'VAT 14', 'amount' => 14, 'is_tax_group' => 0,
            'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('products')->where('id', $v->product_id)->update(['tax' => $tax]);
        $customer = DB::table('contacts')->where('business_id', 1)->where('type', 'customer')->value('id');
        $this->api('POST', '/cash-register/open', ['location_id' => 1, 'amount' => 0])->assertOk();

        foreach ([['fixed', 14], ['percentage', 12.28070175]] as [$type, $amount]) {
            $id = $this->api('POST', '/pos/sales', ['location_id' => 1, 'contact_id' => $customer, 'status' => 'final', 'payments' => [],
                'lines' => [['variation_id' => $v->id, 'quantity' => 1, 'unit_price_inc_tax' => 114, 'discount_type' => $type, 'discount_amount' => $amount]],
            ])->assertOk()->json('data.id');
            $line = DB::table('transaction_sell_lines')->where('transaction_id', $id)->first();
            $this->assertEqualsWithDelta(100, DB::table('transactions')->where('id', $id)->value('final_total'), 0.01, $type);
            $this->assertEqualsWithDelta(100, $line->unit_price_before_discount, 0.01, $type);
            $this->assertEqualsWithDelta(87.72, $line->unit_price, 0.01, $type);
            $this->assertEqualsWithDelta(100, $line->unit_price_inc_tax, 0.01, $type);
            $this->assertEqualsWithDelta(12.28, $line->item_tax, 0.01, $type);
        }
    }
}
