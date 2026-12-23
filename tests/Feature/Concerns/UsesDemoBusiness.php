<?php

namespace Tests\Feature\Concerns;

use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

/**
 * Feature tests run against a migrated database seeded the way CI seeds it
 * (`db:seed` + `db:seed --class=DummyBusinessSeeder`): business 1 "Awesome
 * Shop" with user admin, plus a few other businesses. Every test runs inside a
 * transaction that is rolled back, so the database is left as it was.
 *
 * Locally: `php artisan pos:setup --test-db` creates and seeds pos_testing
 * (the database phpunit.xml points at).
 */
trait UsesDemoBusiness
{
    use DatabaseTransactions;

    protected $business_id = 1;

    protected $location_id;

    protected $user;

    protected function setUpDemoBusiness(): void
    {
        try {
            $this->user = User::where('username', 'admin')->where('business_id', $this->business_id)->first();
        } catch (\Throwable $e) {
            $this->markTestSkipped('No migrated test database: '.$e->getMessage());
        }
        if (empty($this->user)) {
            $this->markTestSkipped('The test database is not seeded with DummyBusinessSeeder.');
        }

        $this->location_id = DB::table('business_locations')->where('business_id', $this->business_id)->orderBy('id')->value('id');
        $this->actingAs($this->user);

        // the business's clock, as every request of the app runs on (the Timezone
        // middleware): dates a test writes then fall on the same day the app sees,
        // whatever the hour the suite runs
        date_default_timezone_set(DB::table('business')->where('id', $this->business_id)->value('time_zone') ?: config('app.timezone'));
    }

    /** Current stock of a variation at a location. */
    protected function stock($variation_id, $location_id = null): float
    {
        return (float) DB::table('variation_location_details')
            ->where('variation_id', $variation_id)
            ->where('location_id', $location_id ?? $this->location_id)
            ->value('qty_available');
    }

    /**
     * A plain stock-tracked variation of business 1 with at least $min in
     * stock at the main location: single product, no serials, lots or
     * expiry, so a sale or adjustment moves the number by exactly the qty.
     */
    protected function stockedVariation(float $min = 5): object
    {
        $row = DB::table('variations as v')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('variation_location_details as vld', 'vld.variation_id', '=', 'v.id')
            ->where('p.business_id', $this->business_id)
            ->where('p.enable_stock', 1)
            ->where('p.type', 'single')
            ->where(function ($q) {
                $q->whereNull('p.enable_sr_no')->orWhere('p.enable_sr_no', 0);
            })
            ->whereNull('p.expiry_period')
            ->whereNull('v.deleted_at')
            ->where('vld.location_id', $this->location_id)
            ->where('vld.qty_available', '>=', $min)
            ->select('v.id as variation_id', 'p.id as product_id', 'p.unit_id', 'v.sell_price_inc_tax', 'v.default_purchase_price')
            ->orderBy('v.id')
            ->first();

        if (empty($row)) {
            $this->markTestSkipped("No stocked single product with at least $min units in the demo data.");
        }

        return $row;
    }

    /** "now" in the business's own date + time format, as the forms send it. */
    protected function formDate(): string
    {
        $business = DB::table('business')->find($this->business_id);
        $time = $business->time_format == 12 ? 'h:i A' : 'H:i';

        return now()->format($business->date_format.' '.$time);
    }

    protected function openCashRegister(): void
    {
        DB::table('cash_registers')->insert([
            'business_id' => $this->business_id,
            'location_id' => $this->location_id,
            'user_id' => $this->user->id,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The newest transaction of a type for business 1 (created by the request under test). */
    protected function latestTransaction(string $type): ?object
    {
        return DB::table('transactions')
            ->where('business_id', $this->business_id)
            ->where('type', $type)
            ->orderByDesc('id')
            ->first();
    }
}
