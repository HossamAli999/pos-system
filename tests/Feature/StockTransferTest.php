<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Stock transfers between two locations of a business: status changes,
 * edits, deletion, and what may not be transferred.
 */
class StockTransferTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private int $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        $loc = (array) DB::table('business_locations')->find($this->location_id);
        unset($loc['id']);
        $loc['name'] = 'Second branch';
        $loc['location_id'] = 'BLTEST'.uniqid();
        $this->to = DB::table('business_locations')->insertGetId($loc);
    }

    private function row(object $v, $qty): array
    {
        return [
            'product_id' => $v->product_id, 'variation_id' => $v->variation_id, 'enable_stock' => 1, 'quantity' => $qty,
            'base_unit_multiplier' => 1, 'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id,
            'unit_price' => $v->default_purchase_price, 'price' => $v->default_purchase_price * $qty,
        ];
    }

    private function transfer(array $rows, string $status = 'completed', array $extra = []): bool
    {
        $this->post('/stock-transfers', array_merge([
            'transaction_date' => $this->formDate(), 'status' => $status,
            'location_id' => $this->location_id, 'transfer_location_id' => $this->to,
            'final_total' => 0, 'products' => $rows, 'shipping_charges' => 0,
        ], $extra))->assertRedirect();

        return (bool) (session('status')['success'] ?? false);
    }

    private function transferCount(): int
    {
        return DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell_transfer')->count();
    }

    public function test_completing_a_pending_transfer_moves_stock_once()
    {
        $v = $this->stockedVariation(3);
        $from = $this->stock($v->variation_id);

        $this->assertTrue($this->transfer([$this->row($v, 2)], 'pending'));
        $this->assertEqualsWithDelta($from, $this->stock($v->variation_id), 0.0001, 'pending moves nothing');
        $transfer = $this->latestTransaction('sell_transfer');

        $this->post('/stock-transfers/update-status/'.$transfer->id, ['status' => 'completed'], $this->ajax)->assertJson(['success' => 1]);
        $this->assertEqualsWithDelta($from - 2, $this->stock($v->variation_id), 0.0001);
        $this->assertEqualsWithDelta(2, $this->stock($v->variation_id, $this->to), 0.0001);

        // again, or back to pending: refused, stock unchanged
        $this->post('/stock-transfers/update-status/'.$transfer->id, ['status' => 'completed'], $this->ajax)->assertJson(['success' => 0]);
        $this->post('/stock-transfers/update-status/'.$transfer->id, ['status' => 'pending'], $this->ajax)->assertJson(['success' => 0]);
        $this->assertEqualsWithDelta($from - 2, $this->stock($v->variation_id), 0.0001);
        $this->assertEqualsWithDelta(2, $this->stock($v->variation_id, $this->to), 0.0001);
        $this->assertSame('final', DB::table('transactions')->find($transfer->id)->status);
    }

    public function test_a_completed_transfer_cannot_be_edited_and_deleting_it_moves_stock_back()
    {
        $v = $this->stockedVariation(3);
        $from = $this->stock($v->variation_id);
        $this->assertTrue($this->transfer([$this->row($v, 2)]));
        $transfer = $this->latestTransaction('sell_transfer');

        $this->put('/stock-transfers/'.$transfer->id, ['transaction_date' => $this->formDate(), 'status' => 'completed',
            'final_total' => 0, 'shipping_charges' => 0, 'products' => [$this->row($v, 2)], ])->assertRedirect();
        $this->assertFalse((bool) session('status')['success']);
        $this->assertEqualsWithDelta($from - 2, $this->stock($v->variation_id), 0.0001);

        $this->delete('/stock-transfers/'.$transfer->id, [], $this->ajax)->assertJson(['success' => 1]);
        $this->assertEqualsWithDelta($from, $this->stock($v->variation_id), 0.0001);
        $this->assertEqualsWithDelta(0, $this->stock($v->variation_id, $this->to), 0.0001);
        $this->assertNull(DB::table('transactions')->find($transfer->id));
    }

    public function test_a_pending_transfer_can_be_edited_then_completed()
    {
        $v = $this->stockedVariation(4);
        $from = $this->stock($v->variation_id);
        $this->assertTrue($this->transfer([$this->row($v, 1)], 'pending'));
        $transfer = $this->latestTransaction('sell_transfer');
        $line = DB::table('transaction_sell_lines')->where('transaction_id', $transfer->id)->first();

        $this->put('/stock-transfers/'.$transfer->id, ['transaction_date' => $this->formDate(), 'status' => 'completed',
            'final_total' => 0, 'shipping_charges' => 0,
            'products' => [array_merge($this->row($v, 3), ['transaction_sell_lines_id' => $line->id])], ])->assertRedirect();
        $this->assertTrue((bool) session('status')['success']);
        $this->assertEqualsWithDelta($from - 3, $this->stock($v->variation_id), 0.0001);
        $this->assertEqualsWithDelta(3, $this->stock($v->variation_id, $this->to), 0.0001);
    }

    public function test_bad_transfers_are_refused()
    {
        $v = $this->stockedVariation(2);
        $from = $this->stock($v->variation_id);
        $count = $this->transferCount();

        $this->assertFalse($this->transfer([$this->row($v, -2)]), 'negative quantity');
        $this->assertFalse($this->transfer([$this->row($v, 0)]), 'zero quantity');
        $this->assertFalse($this->transfer([$this->row($v, 1)], 'completed', ['transfer_location_id' => $this->location_id]), 'same location');
        $this->assertFalse($this->transfer([$this->row($v, 1)], 'done'), 'unknown status');
        $foreign = DB::table('business_locations')->where('business_id', '!=', $this->business_id)->value('id');
        if ($foreign) {
            $this->assertFalse($this->transfer([$this->row($v, 1)], 'completed', ['location_id' => $foreign]), 'foreign source');
            $this->assertFalse($this->transfer([$this->row($v, 1)], 'completed', ['transfer_location_id' => $foreign]), 'foreign destination');
        }

        $this->assertSame($count, $this->transferCount());
        $this->assertEqualsWithDelta($from, $this->stock($v->variation_id), 0.0001);
        $this->assertStringNotContainsString('SQLSTATE', (string) session('status')['msg']);
    }

    public function test_a_transfer_of_another_business_cannot_be_deleted_or_changed()
    {
        $foreign = DB::table('transactions')->where('business_id', '!=', $this->business_id)->where('type', 'sell_transfer')->first();
        if (! $foreign) {
            $this->markTestSkipped('No transfer of another business in the seed.');
        }
        $this->delete('/stock-transfers/'.$foreign->id, [], $this->ajax)->assertJson(['success' => 0]);
        $this->post('/stock-transfers/update-status/'.$foreign->id, ['status' => 'completed'], $this->ajax)->assertJson(['success' => 0]);
        $this->assertNotNull(DB::table('transactions')->find($foreign->id));
        $this->assertSame($foreign->status, DB::table('transactions')->find($foreign->id)->status);
    }
}
