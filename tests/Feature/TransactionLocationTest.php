<?php

namespace Tests\Feature;

use App\Transaction;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Whatever its type and whoever saves it, a transaction stays at a location
 * of its own business: an admin with "all locations" was let through with
 * another business's location (the expense form took one).
 */
class TransactionLocationTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    public function test_no_type_of_transaction_can_be_saved_at_another_business_location()
    {
        $foreign = (int) DB::table('business_locations')->where('business_id', '!=', $this->business_id)->value('id');
        $this->assertGreaterThan(0, $foreign);

        foreach (['sell', 'purchase', 'expense', 'sell_return', 'purchase_return', 'stock_adjustment',
            'sell_transfer', 'purchase_transfer', 'opening_stock', 'opening_balance', 'payroll'] as $type) {
            $refused = false;
            try {
                Transaction::create([
                    'business_id' => $this->business_id, 'location_id' => $foreign, 'type' => $type, 'status' => 'final',
                    'payment_status' => 'due', 'transaction_date' => now(), 'final_total' => 1, 'created_by' => $this->user->id,
                ]);
            } catch (\App\Exceptions\CrossBusinessReferenceException $e) {
                $refused = true;
            }
            $this->assertTrue($refused, $type.' at another business location is refused');
        }

        // moving an existing sale there is refused too
        $sale = Transaction::where('business_id', $this->business_id)->where('type', 'sell')->first();
        $this->expectException(\App\Exceptions\CrossBusinessReferenceException::class);
        $sale->update(['location_id' => $foreign]);
    }

    public function test_its_own_locations_are_fine()
    {
        $t = Transaction::create([
            'business_id' => $this->business_id, 'location_id' => $this->location_id, 'type' => 'expense', 'status' => 'final',
            'payment_status' => 'due', 'transaction_date' => now(), 'final_total' => 1, 'created_by' => $this->user->id,
        ]);
        $this->assertNotNull($t->id);
    }
}
