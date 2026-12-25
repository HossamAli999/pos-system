<?php

namespace App\Http\Controllers\Api\V1;

use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The reports the app shows natively, worked out by the same Util methods as
 * the portal's report pages (which keep to the user's locations). Every
 * other report opens as the portal page.
 */
class ReportController extends ApiController
{
    public function __construct(protected TransactionUtil $transactionUtil, protected ProductUtil $productUtil)
    {
    }

    /** start_date, end_date (Y-m-d, this month by default) and an optional location the user may see. */
    private function period(Request $request): array
    {
        $valid = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $start = $valid($request->input('start_date')) ? $request->input('start_date') : now()->startOfMonth()->format('Y-m-d');
        $end = $valid($request->input('end_date')) ? $request->input('end_date') : now()->format('Y-m-d');
        $location_id = $request->input('location_id') ?: null;
        if ($location_id) {
            $this->assertLocation($location_id);
        }

        return [$start, $end, $location_id];
    }

    public function profitLoss(Request $request)
    {
        $this->requireAny(['profit_loss_report.view']);
        [$start, $end, $location_id] = $this->period($request);
        $data = $this->transactionUtil->getProfitLossDetails($this->businessId(), $location_id, $start, $end);
        $keys = ['opening_stock', 'closing_stock', 'total_purchase', 'total_purchase_shipping_charge', 'total_purchase_additional_expense',
            'total_purchase_discount', 'total_purchase_return', 'total_sell', 'total_sell_discount', 'total_sell_return', 'total_sell_shipping_charge',
            'total_sell_additional_expense', 'total_sell_round_off', 'total_expense', 'total_adjustment', 'total_recovered',
            'total_transfer_shipping_charges', 'total_reward_amount', 'gross_profit', 'net_profit'];

        $out = [];
        foreach ($keys as $key) {
            $out[$key] = (float) ($data[$key] ?? 0);
        }

        return response()->json(['data' => $out + ['start_date' => $start, 'end_date' => $end]]);
    }

    public function trendingProducts(Request $request)
    {
        $this->requireAny(['trending_product_report.view']);
        [$start, $end, $location_id] = $this->period($request);
        $rows = $this->productUtil->getTrendingProducts($this->businessId(), [
            'start_date' => $start, 'end_date' => $end, 'location_id' => $location_id, 'limit' => min((int) $request->input('limit', 10), 50),
        ]);

        return response()->json(['data' => collect($rows)->map(fn ($r) => [
            'product' => $r->product, 'sku' => $r->sku, 'unit' => $r->unit, 'total_unit_sold' => (float) $r->total_unit_sold,
        ])->values()]);
    }

    public function expenses(Request $request)
    {
        $this->requireAny(['expense_report.view']);
        [$start, $end, $location_id] = $this->period($request);
        $rows = $this->transactionUtil->getExpenseReport($this->businessId(), ['start_date' => $start, 'end_date' => $end, 'location_id' => $location_id]);

        return response()->json(['data' => collect($rows)->map(fn ($r) => [
            'category' => $r->category ?: __('report.others'), 'total' => (float) $r->total_expense,
        ])->sortByDesc('total')->values()]);
    }

    /** Stock at the user's locations: quantity, alert level and, for users who may see costs, value. */
    public function stock(Request $request)
    {
        $this->requireAny(['stock_report.view']);
        $business_id = $this->businessId();
        $location_id = $request->input('location_id') ?: null;
        if ($location_id) {
            $this->assertLocation($location_id);
        }
        $sees_cost = auth()->user()->can('view_purchase_price') || auth()->user()->can('purchase.create');

        $query = DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('product_variations as pv', 'pv.id', '=', 'v.product_variation_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->where('p.business_id', $business_id)->where('p.enable_stock', 1)->whereNull('v.deleted_at');
        $permitted = auth()->user()->permitted_locations();
        if ($permitted != 'all') {
            $query->whereIn('vld.location_id', $permitted);
        }
        if ($location_id) {
            $query->where('vld.location_id', $location_id);
        }
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($w) => $w->where('p.name', 'like', "%{$q}%")->orWhere('v.sub_sku', 'like', "%{$q}%"));
        }
        $totals = (clone $query)->selectRaw('SUM(vld.qty_available * v.default_purchase_price) as by_cost, SUM(vld.qty_available * v.sell_price_inc_tax) as by_price')->first();
        if ($request->boolean('low_only')) {
            $query->whereNotNull('p.alert_quantity')->havingRaw('SUM(vld.qty_available) <= p.alert_quantity');
        }
        $page = $query->groupBy('v.id', 'p.name', 'p.type', 'pv.name', 'v.name', 'v.sub_sku', 'u.short_name', 'p.alert_quantity', 'v.default_purchase_price', 'v.sell_price_inc_tax')
            ->select('v.id', 'p.name', 'p.type', 'pv.name as pv_name', 'v.name as v_name', 'v.sub_sku', 'u.short_name as unit', 'p.alert_quantity',
                'v.default_purchase_price', 'v.sell_price_inc_tax', DB::raw('SUM(vld.qty_available) as qty'))
            ->orderBy('p.name')->paginate($this->perPage());

        $res = $this->paginated($page, function ($r) use ($sees_cost) {
            $qty = (float) $r->qty;

            return [
                'variation_id' => $r->id,
                'name' => $r->type == 'variable' ? $r->name.' - '.$r->pv_name.' - '.$r->v_name : $r->name,
                'sku' => $r->sub_sku,
                'unit' => $r->unit,
                'qty' => $qty,
                'alert_quantity' => $r->alert_quantity !== null ? (float) $r->alert_quantity : null,
                'value_by_price' => $qty * (float) $r->sell_price_inc_tax,
                'value_by_cost' => $sees_cost ? $qty * (float) $r->default_purchase_price : null,
            ];
        });
        $body = $res->getData(true);
        $body['totals'] = [
            'by_price' => (float) $totals->by_price,
            'by_cost' => $sees_cost ? (float) $totals->by_cost : null,
        ];

        return response()->json($body);
    }
}
