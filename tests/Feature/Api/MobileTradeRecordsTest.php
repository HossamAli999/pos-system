<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesRecords;
use Tests\TestCase;

/** Sales, orders, returns and shipments through the app's general screens. */
class MobileTradeRecordsTest extends TestCase
{
    use UsesRecords;

    private function customer(): int
    {
        return DB::table('contacts')->where('business_id', 1)->where('type', 'customer')->whereNull('deleted_at')->value('id');
    }

    private function supplier(): int
    {
        return DB::table('contacts')->where('business_id', 1)->where('type', 'supplier')->whereNull('deleted_at')->value('id');
    }

    private function line(int $variation, float $quantity, float $price, array $more = []): array
    {
        return $more + ['variation_id' => $variation, 'quantity' => $quantity, 'unit_price' => $price, 'line_discount_type' => 'fixed'];
    }

    private function t(int $id): object
    {
        return DB::table('transactions')->find($id);
    }

    public function test_a_sale_is_added_changed_returned_and_deleted()
    {
        [$a, $b] = $this->stocked(2);
        $start = [$this->qty($a->id, 1), $this->qty($b->id, 1)];
        $form = $this->filled($this->fields('/records/sells/new'), ['contact_id' => $this->customer(), 'location_id' => 1, 'status' => 'final',
            'products' => [$this->line($a->id, 2, 100, ['line_discount_type' => 'percentage', 'line_discount_amount' => 10])], 'discount_amount' => 5, 'shipping_charges' => 15, 'pay_amount' => 50]);
        $this->api('POST', '/records/sells', $form)->assertCreated();
        $id = $this->newest('sells');
        $t = $this->t($id);
        $this->assertEquals([190, 180, 1, 'partial'], [(float) $t->final_total, (float) $t->total_before_tax, $t->is_direct_sale, $t->payment_status]);
        $this->assertSame($start[0] - 2, $this->qty($a->id, 1));

        // an edit that changes nothing leaves every figure as it was
        $edit = $this->fields("/records/sells/$id/edit");
        $paid = DB::table('transaction_payments')->where('transaction_id', $id)->get(['id', 'amount', 'method'])->all();
        $this->api('PUT', "/records/sells/$id", $this->filled($edit))->assertOk();
        $same = $this->t($id);
        foreach (['final_total', 'total_before_tax', 'tax_amount', 'discount_amount', 'invoice_no', 'payment_status', 'transaction_date'] as $k) {
            $this->assertEquals($k === 'transaction_date' ? substr($t->$k, 0, 16) : $t->$k, $k === 'transaction_date' ? substr($same->$k, 0, 16) : $same->$k, $k);
        }
        $this->assertEquals($paid, DB::table('transaction_payments')->where('transaction_id', $id)->get(['id', 'amount', 'method'])->all());
        $this->assertSame($start[0] - 2, $this->qty($a->id, 1));

        $lines = collect($edit)->firstWhere('key', 'products')['value'];
        $this->api('PUT', "/records/sells/$id", ['products' => [['quantity' => 3] + $lines[0], $this->line($b->id, 1, 40)]] + $this->filled($edit))->assertOk();
        $this->assertEqualsWithDelta(3 * 90 + 40 - 5 + 15, (float) $this->t($id)->final_total, 0.01);
        $this->assertSame([$start[0] - 3, $start[1] - 1], [$this->qty($a->id, 1), $this->qty($b->id, 1)]);

        $return = collect($this->api('GET', "/records/sells/$id")->assertOk()->json('data.actions'))->firstWhere('key', 'return');
        $rows = collect($return['fields'])->firstWhere('key', 'products')['value'];
        $this->api('POST', "/records/sells/$id/return", $this->filled($return['fields']))->assertStatus(422);
        $this->api('POST', "/records/sells/$id/return", ['products' => [['quantity' => 9] + $rows[0]]] + $this->filled($return['fields']))->assertStatus(422);
        $this->api('POST', "/records/sells/$id/return", ['products' => [['quantity' => 1] + $rows[0]], 'discount_amount' => 0] + $this->filled($return['fields']))->assertOk();
        $this->assertSame($start[0] - 2, $this->qty($a->id, 1));
        $back = $this->newest('sell-returns');
        $this->assertEqualsWithDelta(90, (float) $this->t($back)->final_total, 0.01);
        $this->api('GET', "/records/sell-returns/$back")->assertOk()->assertJsonPath('data.sections.1.lines.0.qty', 1);
        // not while something of it is returned
        $this->api('GET', "/records/sells/$id")->assertJsonPath('data.can_edit', false)->assertJsonPath('data.can_delete', false);
        $this->api('DELETE', "/records/sells/$id")->assertForbidden();
        $this->api('DELETE', "/records/sell-returns/$back")->assertOk();
        $this->api('DELETE', "/records/sells/$id")->assertOk();
        $this->assertSame($start, [$this->qty($a->id, 1), $this->qty($b->id, 1)]);
    }

    public function test_a_quotation_becomes_an_invoice()
    {
        [$a] = $this->stocked();
        $start = $this->qty($a->id, 1);
        $form = $this->filled($this->fields('/records/sells/new'), ['contact_id' => $this->customer(), 'location_id' => 1, 'status' => 'quotation', 'products' => [$this->line($a->id, 2, 75)]]);
        $this->api('POST', '/records/sells', $form)->assertCreated();
        $id = $this->newest('sells');
        $quote = $this->t($id);
        $this->assertEquals(['draft', 'quotation'], [$quote->status, $quote->sub_status]);
        $this->assertSame($start, $this->qty($a->id, 1));
        $this->api('PUT', "/records/sells/$id", ['status' => 'final'] + $this->filled($this->fields("/records/sells/$id/edit")))->assertOk();
        $t = $this->t($id);
        $this->assertSame('final', $t->status);
        $this->assertNotSame($quote->invoice_no, $t->invoice_no);
        $this->assertSame($start - 2, $this->qty($a->id, 1));

        $this->api('POST', '/records/sells', $form)->assertCreated();
        $id = $this->newest('sells');
        $this->api('POST', "/records/sells/$id/finalize")->assertOk();
        $this->assertSame('final', $this->t($id)->status);
        $this->assertSame($start - 4, $this->qty($a->id, 1));
    }

    public function test_a_sales_order_is_invoiced_in_parts()
    {
        [$a] = $this->stocked();
        $start = $this->qty($a->id, 1);
        $form = $this->filled($this->fields('/records/sales-orders/new'), ['contact_id' => $this->customer(), 'location_id' => 1, 'products' => [$this->line($a->id, 3, 60)], 'shipping_status' => 'ordered']);
        $this->api('POST', '/records/sales-orders', $form)->assertCreated();
        $id = $this->newest('sales-orders');
        $this->assertEquals(['sales_order', 'ordered', 180], [$this->t($id)->type, $this->t($id)->status, (float) $this->t($id)->final_total]);
        $edit = $this->fields("/records/sales-orders/$id/edit");
        $line = collect($edit)->firstWhere('key', 'products')['value'][0];
        $this->api('PUT', "/records/sales-orders/$id", ['products' => [['quantity' => 4] + $line]] + $this->filled($edit))->assertOk();
        $this->assertEquals(['ordered', 240], [$this->t($id)->status, (float) $this->t($id)->final_total]);
        $this->assertSame($start, $this->qty($a->id, 1));

        $invoice = fn () => collect($this->api('GET', "/records/sales-orders/$id")->assertOk()->json('data.actions'))->firstWhere('key', 'invoice');
        $fields = $invoice()['fields'];
        $row = collect($fields)->firstWhere('key', 'products')['value'][0];
        $this->assertEquals(4, $row['quantity']);
        $this->api('POST', "/records/sales-orders/$id/invoice", ['products' => [['quantity' => 5] + $row]] + $this->filled($fields))->assertStatus(422);
        $this->api('POST', "/records/sales-orders/$id/invoice", ['products' => [['quantity' => 1] + $row]] + $this->filled($fields))->assertOk();
        $this->assertSame('partial', $this->t($id)->status);
        $this->assertSame($start - 1, $this->qty($a->id, 1));
        $fields = $invoice()['fields'];
        $this->api('POST', "/records/sales-orders/$id/invoice", ['pay_amount' => 180] + $this->filled($fields))->assertOk();
        $this->assertSame('completed', $this->t($id)->status);
        $this->assertNull($invoice());
        $sale = $this->t($this->newest('sells'));
        $this->assertEquals([180, 'paid', 'final'], [(float) $sale->final_total, $sale->payment_status, $sale->status]);
        $this->assertSame($start - 4, $this->qty($a->id, 1));
    }

    public function test_deleting_a_sales_order_leaves_the_stock()
    {
        [$a] = $this->stocked();
        $start = $this->qty($a->id, 1);
        $this->api('POST', '/records/sales-orders', $this->filled($this->fields('/records/sales-orders/new'), ['contact_id' => $this->customer(), 'location_id' => 1, 'products' => [$this->line($a->id, 3, 60)]]))->assertCreated();
        $id = $this->newest('sales-orders');
        $this->api('DELETE', "/records/sales-orders/$id")->assertOk();
        $this->assertSame($start, $this->qty($a->id, 1));
        $this->assertDatabaseMissing('transactions', ['id' => $id]);
    }

    public function test_shipping_is_changed()
    {
        [$a] = $this->stocked();
        $this->api('POST', '/records/sells', $this->filled($this->fields('/records/sells/new'), ['contact_id' => $this->customer(), 'location_id' => 1, 'status' => 'final',
            'products' => [$this->line($a->id, 1, 10)], 'shipping_status' => 'ordered', 'shipping_address' => '5 Nile St']))->assertCreated();
        $id = $this->newest('shipments');
        $action = $this->api('GET', "/records/shipments/$id")->assertOk()->json('data.actions.0');
        $this->api('POST', "/records/shipments/$id/shipping", ['shipping_status' => 'delivered', 'delivered_to' => 'Mona'] + $this->filled($action['fields']))->assertOk();
        $this->assertEquals(['delivered', 'Mona', '5 Nile St'], [$this->t($id)->shipping_status, $this->t($id)->delivered_to, $this->t($id)->shipping_address]);
    }

    public function test_a_purchase_order_is_received_and_a_requisition_added()
    {
        [$a] = $this->stocked();
        $start = $this->qty($a->id, 1);
        $this->api('POST', '/records/purchase-requisitions', $this->filled($this->fields('/records/purchase-requisitions/new'), ['location_id' => 1, 'products' => [['variation_id' => $a->id, 'quantity' => 7]]]))->assertCreated();
        $req = $this->newest('purchase-requisitions');
        $this->api('GET', "/records/purchase-requisitions/$req")->assertOk()->assertJsonPath('data.sections.1.lines.0.qty', 7);
        $this->api('DELETE', "/records/purchase-requisitions/$req")->assertOk();

        $this->api('POST', '/records/purchase-orders', $this->filled($this->fields('/records/purchase-orders/new'), ['contact_id' => $this->supplier(), 'location_id' => 1,
            'products' => [['variation_id' => $a->id, 'quantity' => 4, 'unit_price' => 20, 'discount_percent' => 10]], 'shipping_charges' => 8]))->assertCreated();
        $id = $this->newest('purchase-orders');
        $total = (float) $this->t($id)->final_total;
        $this->api('PUT', "/records/purchase-orders/$id", $this->filled($this->fields("/records/purchase-orders/$id/edit")))->assertOk();
        $this->assertEqualsWithDelta($total, (float) $this->t($id)->final_total, 0.001);

        $receive = $this->api('GET', "/records/purchase-orders/$id")->assertOk()->json('data.actions.0');
        $this->assertSame('receive', $receive['key']);
        $row = collect($receive['fields'])->firstWhere('key', 'products')['value'][0];
        $this->assertEquals(18, $row['unit_price']);
        $this->api('POST', "/records/purchase-orders/$id/receive", ['products' => [['quantity' => 1] + $row]] + $this->filled($receive['fields']))->assertOk();
        $this->assertSame('partial', $this->t($id)->status);
        $this->assertSame($start + 1, $this->qty($a->id, 1));
        $receive = $this->api('GET', "/records/purchase-orders/$id")->assertOk()->json('data.actions.0');
        $this->api('POST', "/records/purchase-orders/$id/receive", $this->filled($receive['fields']))->assertOk();
        $this->assertSame('completed', $this->t($id)->status);
        $this->assertSame($start + 4, $this->qty($a->id, 1));
    }

    public function test_goods_go_back_to_a_supplier()
    {
        [$a] = $this->stocked();
        $start = $this->qty($a->id, 1);
        $this->api('POST', '/records/purchase-returns', $this->filled($this->fields('/records/purchase-returns/new'), ['contact_id' => $this->supplier(), 'location_id' => 1,
            'products' => [['variation_id' => $a->id, 'quantity' => 2, 'unit_price' => 12.5]]]))->assertCreated();
        $id = $this->newest('purchase-returns');
        $this->assertEquals(25, (float) $this->t($id)->final_total);
        $edit = $this->fields("/records/purchase-returns/$id/edit");
        $line = collect($edit)->firstWhere('key', 'products')['value'][0];
        $this->api('PUT', "/records/purchase-returns/$id", ['products' => [['quantity' => 3] + $line]] + $this->filled($edit))->assertOk();
        $this->assertSame($start - 3, $this->qty($a->id, 1));
        $this->assertEquals(37.5, (float) $this->t($id)->final_total);
        $pay = $this->api('GET', "/records/purchase-returns/$id")->assertOk()->json('data.actions.0');
        $this->api('POST', "/records/purchase-returns/$id/pay", $this->filled($pay['fields']))->assertOk();
        $this->assertSame('paid', $this->t($id)->payment_status);
        $this->api('DELETE', "/records/purchase-returns/$id")->assertOk();
        $this->assertSame($start, $this->qty($a->id, 1));
    }

    /** A line sold by the box takes the box's pieces from stock, whichever way it becomes final. */
    public function test_a_draft_in_a_larger_unit_moves_every_piece()
    {
        [$a] = $this->stocked();
        $start = $this->qty($a->id, 1);
        $base = DB::table('products')->where('id', $a->product_id)->value('unit_id');
        $box = DB::table('units')->insertGetId(['business_id' => 1, 'actual_name' => 'Pair', 'short_name' => 'Pr', 'allow_decimal' => 0, 'base_unit_id' => $base, 'base_unit_multiplier' => 2, 'created_by' => 1]);
        $this->api('POST', '/records/sells', $this->filled($this->fields('/records/sells/new'), ['contact_id' => $this->customer(), 'location_id' => 1, 'status' => 'draft',
            'products' => [$this->line($a->id, 4, 10)]]))->assertCreated();
        $id = $this->newest('sells');
        DB::table('transaction_sell_lines')->where('transaction_id', $id)->update(['sub_unit_id' => $box]);
        $edit = $this->fields("/records/sells/$id/edit");
        $this->assertEquals([2, 20], [collect($edit)->firstWhere('key', 'products')['value'][0]['quantity'], collect($edit)->firstWhere('key', 'products')['value'][0]['unit_price']]);
        $this->api('PUT', "/records/sells/$id", ['status' => 'final'] + $this->filled($edit))->assertOk();
        $this->assertSame($start - 4, $this->qty($a->id, 1));
        $this->assertEquals(40, (float) $this->t($id)->final_total);
        $this->api('PUT', "/records/sells/$id", ['status' => 'draft'] + $this->filled($this->fields("/records/sells/$id/edit")))->assertOk();
        $this->assertSame($start, $this->qty($a->id, 1));
    }
}
