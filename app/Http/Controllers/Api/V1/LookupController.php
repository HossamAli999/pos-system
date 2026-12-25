<?php

namespace App\Http\Controllers\Api\V1;

use App\BusinessLocation;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;

/** The pick lists the app's forms need, for this business. */
class LookupController extends ApiController
{
    public function index(Request $request, TransactionUtil $transactionUtil)
    {
        $business_id = $this->businessId();
        $location_id = $request->input('location_id');
        $location = null;
        if (! empty($location_id)) {
            $this->assertLocation($location_id);
            $location = BusinessLocation::where('business_id', $business_id)->find($location_id);
        }
        $accounts = ! empty($location->default_payment_accounts) ? json_decode($location->default_payment_accounts, true) : [];
        $pairs = fn ($rows) => $rows->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values();

        return response()->json(['data' => [
            'payment_methods' => collect($transactionUtil->payment_types($location_id, false, $business_id))
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'account_id' => $accounts[$key]['account'] ?? null])->values(),
            'units' => \App\Unit::where('business_id', $business_id)->whereNull('base_unit_id')->get(['id', 'actual_name', 'short_name', 'allow_decimal'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->actual_name, 'short_name' => $u->short_name, 'allow_decimal' => (bool) $u->allow_decimal]),
            'categories' => \App\Category::where('business_id', $business_id)->where('category_type', 'product')->where('parent_id', 0)
                ->orderBy('name')->get(['id', 'name']),
            'brands' => $pairs(\App\Brands::where('business_id', $business_id)->orderBy('name')->pluck('name', 'id')),
            'tax_rates' => \App\TaxRate::where('business_id', $business_id)->where('is_tax_group', 0)->get(['id', 'name', 'amount'])
                ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'amount' => (float) $t->amount]),
            'expense_categories' => \App\ExpenseCategory::where('business_id', $business_id)->whereNull('parent_id')
                ->orderBy('name')->get(['id', 'name']),
        ]]);
    }
}
