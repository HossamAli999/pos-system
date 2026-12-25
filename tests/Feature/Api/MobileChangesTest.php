<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesMobileApi;
use Tests\TestCase;

/**
 * Changing what is already saved from the app: a purchase, its return, a
 * contact and their ledger; and finding a product by its barcode.
 */
class MobileChangesTest extends TestCase
{
    use UsesMobileApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMobileApi();
    }

    /** Two stocked products at location 1, the first taxed at 10%. */
    private function products(): array
    {
        $rows = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('product_locations as pl', fn ($j) => $j->on('pl.product_id', '=', 'p.id')->where('pl.location_id', 1))
            ->join('variation_location_details as vld', fn ($j) => $j->on('vld.variation_id', '=', 'v.id')->where('vld.location_id', 1))
            ->where('p.business_id', 1)->where('p.type', 'single')->where('p.enable_stock', 1)->where('p.not_for_selling', 0)->where('p.is_inactive', 0)
            ->whereNull('v.deleted_at')->where('vld.qty_available', '>', 5)
            ->select('v.id', 'v.product_id', 'v.sub_sku')->limit(2)->get()->all();
        $tax = DB::table('tax_rates')->insertGetId(['business_id' => 1, 'name' => 'Ten', 'amount' => 10, 'created_by' => 1]);
        DB::table('products')->where('id', $rows[0]->product_id)->update(['tax' => $tax]);
        DB::table('variations')->where('id', $rows[0]->id)->update(['default_sell_price' => 100, 'sell_price_inc_tax' => 110]);
        DB::table('products')->where('id', $rows[1]->product_id)->update(['tax' => null]);

        return $rows;
    }

    private function qty(int $variation): float
    {
        return (float) DB::table('variation_location_details')->where('variation_id', $variation)->where('location_id', 1)->value('qty_available');
    }

    private function supplier(): int
    {
        return DB::table('contacts')->where('business_id', 1)->whereIn('type', ['supplier', 'both'])->value('id');
    }

    public function test_a_purchase_is_changed_and_keeps_what_the_app_does_not_show()
    {
        [$a, $b] = $this->products();
        $start = [$this->qty($a->id), $this->qty($b->id)];
        $data = $this->api('POST', '/purchases', ['location_id' => 1, 'contact_id' => $this->supplier(), 'status' => 'received',
            'lines' => [['variation_id' => $a->id, 'quantity' => 4, 'purchase_price' => 10], ['variation_id' => $b->id, 'quantity' => 1, 'purchase_price' => 5]],
        ])->assertCreated()->json('data');
        $id = $data['id'];
        $this->assertTrue($data['can_edit']);
        $this->assertNull($data['edit_blocked']);
        // buying does not change the selling price of a taxed product
        $this->assertEquals(110, DB::table('variations')->where('id', $a->id)->value('sell_price_inc_tax'));

        DB::table('transactions')->where('id', $id)->update(['additional_expense_key_1' => 'Customs', 'additional_expense_value_1' => 7,
            'final_total' => DB::raw('final_total + 7'), 'custom_field_1' => 'kept', 'transaction_date' => now()->subDay()->format('Y-m-d H:i:00')]);
        DB::table('purchase_lines')->where('id', $data['lines'][0]['id'])->update(['lot_number' => 'L-9', 'exp_date' => '2030-05-20']);
        $before = DB::table('transactions')->find($id);

        // the first line grows, the second goes, and a new one comes
        $changed = $this->api('PUT', '/purchases/'.$id, ['contact_id' => $this->supplier(), 'status' => 'received',
            'lines' => [
                ['id' => $data['lines'][0]['id'], 'variation_id' => $a->id, 'quantity' => 6, 'purchase_price' => 12.5, 'discount_percent' => 20],
                ['variation_id' => $b->id, 'quantity' => 3, 'purchase_price' => 2],
            ],
            'discount_type' => 'fixed', 'discount_amount' => 2, 'shipping_charges' => 1.5, 'additional_notes' => 'Changed',
        ])->assertOk()->json('data');
        // 6 × 10 + 10% tax, 3 × 2, less 2, and 1.5 shipping and 7 customs
        $this->assertEquals(78.5, $changed['final_total']);
        $after = DB::table('transactions')->find($id);
        $this->assertEquals(78.5, $after->final_total);
        $this->assertSame($before->transaction_date, $after->transaction_date);
        $this->assertSame([$before->ref_no, 'kept', 'Customs'], [$after->ref_no, $after->custom_field_1, $after->additional_expense_key_1]);
        $line = DB::table('purchase_lines')->find($data['lines'][0]['id']);
        $this->assertSame(['L-9', '2030-05-20'], [$line->lot_number, substr((string) $line->exp_date, 0, 10)]);
        $this->assertSame(2, DB::table('purchase_lines')->where('transaction_id', $id)->count());
        $this->assertEquals([$start[0] + 6, $start[1] + 3], [$this->qty($a->id), $this->qty($b->id)]);
        $this->assertEquals(110, DB::table('variations')->where('id', $a->id)->value('sell_price_inc_tax'));

        // a line of another purchase is not one of this
        $this->api('PUT', '/purchases/'.$id, ['contact_id' => $this->supplier(), 'status' => 'received',
            'lines' => [['id' => 999999, 'variation_id' => $a->id, 'quantity' => 1, 'purchase_price' => 1]]])->assertNotFound();
        DB::table('transactions')->where('id', $id)->update(['business_id' => 2]);
        $this->api('PUT', '/purchases/'.$id, ['contact_id' => $this->supplier(), 'status' => 'received',
            'lines' => [['variation_id' => $a->id, 'quantity' => 1, 'purchase_price' => 1]]])->assertNotFound();
        $this->api('DELETE', '/purchases/'.$id)->assertNotFound();
    }

    public function test_a_purchase_by_the_dozen_and_in_another_number_format_keeps_its_unit()
    {
        DB::table('currencies')->where('id', DB::table('business')->where('id', 1)->value('currency_id'))
            ->update(['thousand_separator' => '.', 'decimal_separator' => ',']);
        [, $b] = $this->products();
        $data = $this->api('POST', '/purchases', ['location_id' => 1, 'contact_id' => $this->supplier(), 'status' => 'received',
            'lines' => [['variation_id' => $b->id, 'quantity' => 24, 'purchase_price' => 1.5]]])->assertCreated()->json('data');
        $unit = DB::table('products')->where('id', $b->product_id)->value('unit_id');
        $dozen = DB::table('units')->insertGetId(['business_id' => 1, 'actual_name' => 'Dozen', 'short_name' => 'Dz', 'allow_decimal' => 1,
            'base_unit_id' => $unit, 'base_unit_multiplier' => 12, 'created_by' => 1]);
        DB::table('purchase_lines')->where('id', $data['lines'][0]['id'])->update(['sub_unit_id' => $dozen]);
        $stock = $this->qty($b->id);

        $line = $this->api('GET', '/purchases/'.$data['id'])->assertOk()->json('data.lines.0');
        $this->assertEquals([2, 18, 'Dz'], [$line['quantity'], $line['price_before_discount'], $line['unit']]);
        $this->api('PUT', '/purchases/'.$data['id'], ['contact_id' => $this->supplier(), 'status' => 'received',
            'lines' => [['id' => $line['id'], 'variation_id' => $b->id, 'quantity' => 2.5, 'purchase_price' => 1018.6]]])
            ->assertOk()->assertJsonPath('data.final_total', 2546.5);
        $row = DB::table('purchase_lines')->find($line['id']);
        $this->assertEquals([30, $dozen], [$row->quantity, $row->sub_unit_id]);
        $this->assertEqualsWithDelta(1018.6 / 12, $row->purchase_price, 0.0001);
        $this->assertEquals($stock + 6, $this->qty($b->id));

        // returned by the dozen too
        $this->api('POST', '/purchases/'.$data['id'].'/return', ['lines' => [['id' => $line['id'], 'quantity' => 0.5]]])
            ->assertOk()->assertJsonPath('data.lines.0.quantity_returned', 0.5);
        $this->assertEquals($stock, $this->qty($b->id));
    }

    public function test_goods_are_returned_to_the_supplier_and_a_purchase_deleted()
    {
        [$a, $b] = $this->products();
        $buy = fn ($status) => $this->api('POST', '/purchases', ['location_id' => 1, 'contact_id' => $this->supplier(), 'status' => $status,
            'lines' => [['variation_id' => $a->id, 'quantity' => 4, 'purchase_price' => 10], ['variation_id' => $b->id, 'quantity' => 2, 'purchase_price' => 5]],
        ])->assertCreated()->json('data');
        $start = $this->qty($a->id);
        $data = $buy('received');
        [$first, $second] = array_column($data['lines'], 'id');
        $this->assertEquals(4, $data['lines'][0]['returnable']);
        $path = '/purchases/'.$data['id'].'/return';

        $this->api('POST', $path, ['lines' => [['id' => $first, 'quantity' => 0]]])->assertStatus(422);
        $this->api('POST', $path, ['lines' => [['id' => $first, 'quantity' => 5]]])->assertStatus(422);
        $this->assertEquals($start + 4, $this->qty($a->id));

        $returned = $this->api('POST', $path, ['lines' => [['id' => $first, 'quantity' => 1]]])->assertOk()->json('data');
        $this->assertEquals(11, $returned['return']['final_total']);
        $this->assertSame(__('lang_v1.return_exist'), $returned['edit_blocked']);
        // the quantities are totals: the first line stays at 1, the second goes to 2
        $again = $this->api('POST', $path, ['lines' => [['id' => $second, 'quantity' => 2]]])->assertOk()->json('data');
        $this->assertEquals(21, $again['return']['final_total']);
        $this->assertSame($returned['return']['ref_no'], $again['return']['ref_no']);
        $this->assertEquals($start + 3, $this->qty($a->id));
        $this->assertSame(1, DB::table('transactions')->where('return_parent_id', $data['id'])->count());

        // neither changed nor deleted while a return stands
        $this->api('PUT', '/purchases/'.$data['id'], ['contact_id' => $this->supplier(), 'status' => 'received',
            'lines' => [['id' => $first, 'variation_id' => $a->id, 'quantity' => 1, 'purchase_price' => 1]]])->assertStatus(422);
        $this->api('DELETE', '/purchases/'.$data['id'])->assertStatus(422);

        $ordered = $buy('ordered');
        $this->assertFalse($ordered['can_return']);
        $this->api('POST', '/purchases/'.$ordered['id'].'/return', ['lines' => [['id' => $ordered['lines'][0]['id'], 'quantity' => 1]]])->assertStatus(422);
        $this->api('DELETE', '/purchases/'.$ordered['id'])->assertOk();
        $this->assertNull(DB::table('transactions')->find($ordered['id']));

        $received = $buy('received');
        $this->api('DELETE', '/purchases/'.$received['id'])->assertOk();
        $this->assertEquals($start + 3, $this->qty($a->id));
    }

    public function test_changing_a_contact_keeps_their_balance_and_limit()
    {
        $id = $this->api('POST', '/contacts', ['type' => 'customer', 'name' => 'Mona Adel', 'mobile' => '0100'])->assertCreated()->json('data.id');
        // the portal's own form has a name to show
        $this->assertSame('Mona Adel', DB::table('contacts')->where('id', $id)->value('first_name'));
        DB::table('contacts')->where('id', $id)->update(['prefix' => 'Mrs', 'first_name' => 'Mona', 'last_name' => 'Adel', 'name' => 'Mrs Mona Adel',
            'credit_limit' => 1500.5, 'custom_field1' => 'kept', 'landline' => '022']);
        app(\App\Utils\TransactionUtil::class)->createOpeningBalanceTransaction(1, $id, 80, 1, false);
        $opening = DB::table('transactions')->where('contact_id', $id)->where('type', 'opening_balance')->value('id');
        DB::table('transaction_payments')->insert(['transaction_id' => $opening, 'business_id' => 1, 'amount' => 30, 'method' => 'cash', 'payment_for' => $id, 'created_by' => 1, 'paid_on' => now()]);

        $data = $this->api('PUT', '/contacts/'.$id, ['name' => 'Mrs Mona Adel', 'mobile' => '0111', 'city' => 'Cairo', 'email' => 'm@example.com'])
            ->assertOk()->assertJsonPath('data.mobile', '0111')->assertJsonPath('data.can_edit', true)->json('data');
        $row = DB::table('contacts')->find($id);
        $this->assertSame(['Mrs Mona Adel', 'Mona', 'Cairo', 'kept', '022'], [$row->name, $row->first_name, $row->city, $row->custom_field1, $row->landline]);
        $this->assertEquals(1500.5, $row->credit_limit);
        $this->assertEquals(80, DB::table('transactions')->where('id', $opening)->value('final_total'));
        $this->assertEquals(50, $data['opening_balance_due']);

        $this->api('PUT', '/contacts/'.$id, ['name' => 'Mona Samir', 'mobile' => '0111', 'credit_limit' => null])->assertOk()->assertJsonPath('data.name', 'Mona Samir');
        $row = DB::table('contacts')->find($id);
        $this->assertSame([null, 'Mona Samir', null, null], [$row->prefix, $row->first_name, $row->last_name, $row->credit_limit]);

        $other = DB::table('contacts')->insertGetId(['business_id' => 2, 'type' => 'customer', 'name' => 'Theirs', 'mobile' => '1', 'created_by' => 1]);
        $this->api('PUT', '/contacts/'.$other, ['name' => 'Mine', 'mobile' => '2'])->assertNotFound();
        $this->api('GET', '/contacts/'.$other.'/ledger', ['start_date' => '2020-01-01', 'end_date' => '2030-01-01'])->assertNotFound();
    }

    public function test_the_ledger_runs_to_what_is_owed()
    {
        [$a] = $this->products();
        $customer = $this->api('POST', '/contacts', ['type' => 'customer', 'name' => 'Ledger', 'mobile' => '0100'])->json('data.id');
        app(\App\Utils\TransactionUtil::class)->createOpeningBalanceTransaction(1, $customer, 40, 1, false);
        $this->api('POST', '/cash-register/open', ['location_id' => 1, 'amount' => 0]);
        $sale = $this->api('POST', '/pos/sales', ['location_id' => 1, 'contact_id' => $customer, 'status' => 'final',
            'lines' => [['variation_id' => $a->id, 'quantity' => 1, 'unit_price_inc_tax' => 110]],
            'payments' => [['amount' => 60, 'method' => 'cash']]])->assertOk()->json('data');

        $dates = ['start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDay()->toDateString()];
        $ledger = $this->api('GET', '/contacts/'.$customer.'/ledger', $dates)->assertOk()->json('data');
        $this->assertSame(['opening', 'sell', 'payment'], array_column($ledger['rows'], 'kind'));
        $this->assertEquals([40, 150, 90], array_column($ledger['rows'], 'balance'));
        $this->assertSame($sale['id'], $ledger['rows'][1]['transaction_id']);
        $this->assertStringNotContainsString('<', $ledger['rows'][2]['note']);
        $this->assertEquals(90, $ledger['balance_due']);
        $this->api('GET', '/contacts/'.$customer.'/ledger')->assertStatus(422);
    }

    public function test_a_barcode_finds_its_product_exactly()
    {
        [$a, $b] = $this->products();
        // a scale's label: prefix 2, four digits of SKU, then 1.250 of it
        DB::table('business')->where('id', 1)->update(['weighing_scale_setting' => json_encode(['label_prefix' => '2', 'product_sku_length' => '3', 'qty_length' => '1', 'qty_length_decimal' => '2'])]);
        $set = function ($row, $sku) {
            DB::table('variations')->where('id', $row->id)->update(['sub_sku' => $sku]);
            DB::table('products')->where('id', $row->product_id)->update(['sku' => $sku]);
        };
        $set($a, '036000291452');
        $set($b, '1234');
        $ids = fn ($code, $path = '/pos/products') => array_column($this->api('GET', $path, ['location_id' => 1, 'code' => $code])->assertOk()->json('data'), 'variation_id');
        $this->assertSame([$a->id], $ids('036000291452'));
        $this->assertSame([$a->id], $ids('0036000291452'));
        $this->assertSame([$a->id], $ids('0036000291452', '/inventory/variations'));
        $this->assertSame([], $ids('03600029145'));

        // that label again: product 1234, 1.250 of it
        $found = $this->api('GET', '/pos/products', ['location_id' => 1, 'code' => '2'.'1234'.'01'.'250'])->assertOk()->json('data.0');
        $this->assertEquals([$b->id, 1.25], [$found['variation_id'], $found['scanned_quantity']]);
    }
}
