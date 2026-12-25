<?php

namespace Tests\Feature\Api\Concerns;

use Illuminate\Support\Facades\DB;

/** Helpers for the app's general screens (/api/v1/records), with every optional module turned on. */
trait UsesRecords
{
    use UsesMobileApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMobileApi();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        // every optional module on
        $modules = json_decode(DB::table('business')->where('id', 1)->value('enabled_modules'), true) ?: [];
        DB::table('business')->where('id', 1)->update(['enabled_modules' => json_encode(array_values(array_unique(array_merge($modules, [
            'purchases', 'add_sale', 'pos_sale', 'stock_transfers', 'stock_adjustment', 'expenses', 'account', 'tables', 'modifiers', 'service_staff',
            'booking', 'kitchen', 'types_of_service', 'subscription', 'manufacturing', 'projects', 'fixed_assets', 'hr', 'crm'])))),
            'common_settings' => json_encode(['enable_purchase_order' => 1, 'enable_purchase_requisition' => 1]),
            'pos_settings' => json_encode(['enable_sales_order' => 1])]);
    }

    /** What the form offers, with the values given here on top. */
    private function filled(array $fields, array $values = []): array
    {
        $out = [];
        foreach ($fields as $f) {
            $out[$f['key']] = $f['value'];
        }

        return $values + $out;
    }

    private function fields(string $path): array
    {
        return $this->api('GET', $path)->assertOk()->json('data.fields');
    }

    private function newest(string $module): int
    {
        return collect($this->api('GET', "/records/$module?per_page=100")->assertOk()->json('data'))->max('id');
    }

    private function stocked(int $n = 1): array
    {
        return DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('product_locations as pl', fn ($j) => $j->on('pl.product_id', '=', 'p.id')->where('pl.location_id', 1))
            ->join('variation_location_details as vld', fn ($j) => $j->on('vld.variation_id', '=', 'v.id')->where('vld.location_id', 1))
            ->where('p.business_id', 1)->where('p.type', 'single')->where('p.enable_stock', 1)->whereNull('v.deleted_at')->where('vld.qty_available', '>', 5)
            ->select('v.id', 'v.product_id')->limit($n)->get()->all();
    }

    private function qty(int $variation, int $location): float
    {
        return (float) DB::table('variation_location_details')->where('variation_id', $variation)->where('location_id', $location)->value('qty_available');
    }

    private function otherLocation(): int
    {
        return DB::table('business_locations')->where('business_id', 1)->where('id', '!=', 1)->value('id')
            ?? \App\BusinessLocation::create(['business_id' => 1, 'name' => 'Branch', 'country' => 'E', 'state' => 'C', 'city' => 'C', 'zip_code' => '1',
                'invoice_scheme_id' => 1, 'invoice_layout_id' => 1])->id;
    }
}
