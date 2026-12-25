<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Records\Module;
use App\Api\Reports\Reports;
use App\Api\Reports\Row;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The reports the app shows natively, worked out by the same Util methods as
 * the portal's report pages (which keep to the user's locations): a few
 * with a screen of their own, the rest described in App\Api\Reports\Reports.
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

    /** The reports this user may open. */
    public function index(Reports $reports)
    {
        return response()->json(['data' => collect($reports->all())->map(fn ($r, $key) => [
            'key' => $key, 'title' => trim($r['title']), 'group' => $r['group'], 'icon' => $r['icon'],
        ])->values()]);
    }

    /** One report: its filters, figures and rows. */
    public function show(Request $request, Reports $reports, RecordController $records, string $key)
    {
        $report = $reports->all()[$key] ?? abort(403, 'Unauthorized action.');
        $fields = array_map(fn ($x) => Module::fill($x), array_values(array_filter($report['filters']())));
        $f = [];
        foreach ($fields as $field) {
            $value = $request->input($field['key'], $field['value']);
            $value = $value === '' || is_array($value) ? null : $value;
            if ($field['type'] === 'select' && $value !== null && ! collect($field['options'])->contains(fn ($o) => (string) $o['id'] === (string) $value)) {
                $value = $field['value'];
            }
            $f[$field['key']] = $value;
        }
        if (! empty($f['location_id'])) {
            $this->assertLocation($f['location_id']);
        }
        $dates = $report['dates'] ?? 'range';
        [$f['start_date'], $f['end_date']] = $dates ? $this->period($request) : [null, null];
        $f['q'] = trim((string) $request->input('q'));

        $page = max(1, (int) $request->input('page', 1));
        $rows = $totals = [];
        $meta = ['current_page' => 1, 'last_page' => 1, 'total' => 0];
        $table = isset($report['table']) ? $report['table']($f) : null;
        if ($table && isset($table['query'])) {
            $found = $table['query']->paginate(50, ['*'], 'page', $page);
            $rows = collect($found->items())->map($table['row'])->all();
            $meta = ['current_page' => $found->currentPage(), 'last_page' => $found->lastPage(), 'total' => $found->total()];
        } elseif ($table) {
            $length = $table['length'] ?? 200;
            $search = $table['search'] ?? array_keys(array_filter($table['cols']));
            $columns = $order = [];
            foreach ($table['cols'] as $data => $name) {
                $columns[] = ['data' => $data, 'name' => $name ?? $data, 'searchable' => in_array($data, $search) ? 'true' : 'false', 'orderable' => $name ? 'true' : 'false', 'search' => ['value' => '', 'regex' => 'false']];
            }
            $at = array_search($table['order'][0], array_keys($table['cols']));
            $answer = $reports->ask($table['call'], ($table['form'] ?? []) + ['draw' => 1, 'start' => ($page - 1) * $length, 'length' => $length, 'columns' => $columns,
                'order' => [['column' => $at, 'dir' => $table['order'][1]]], 'search' => ['value' => $f['q'], 'regex' => 'false']] + $f, $table['args'] ?? []);
            $cells = array_map(fn ($r) => new Row($r), $answer['data'] ?? []);
            $rows = array_map($table['row'], $cells);
            $total = (int) ($answer['recordsFiltered'] ?? 0);
            $meta = ['current_page' => $page, 'last_page' => max(1, (int) ceil($total / $length)), 'total' => $total];
            // a total of one page would mislead, so only when every row is here
            if ($total > 0 && $total <= $length) {
                foreach ($table['totals'] ?? [] as $column => $label) {
                    $totals[] = [$label, collect($cells)->sum(fn ($r) => $r->number($column)), 'money'];
                }
            }
        }
        // "2 Pc(s) × $ 12.50" and dates keep their order inside an Arabic line
        $ltr = fn ($text) => $text === null || preg_match('/\p{Arabic}/u', (string) $text) ? $text : "\u{2066}".$text."\u{2069}";
        $line = fn ($l) => ['label' => rtrim(trim($l[0]), ':'), 'value' => ($l[2] ?? 'text') === 'text' ? $ltr($l[1]) : (float) $l[1], 'type' => $l[2] ?? 'text'];
        $first = $page === 1;

        return response()->json([
            'report' => ['key' => $key, 'title' => trim($report['title']), 'icon' => $report['icon'], 'dates' => $dates ?: null, 'start_date' => $f['start_date'], 'end_date' => $f['end_date'],
                'filters' => array_map(fn ($x) => $records->sent($x), $fields), 'has_rows' => (bool) $table, 'partial' => $meta['last_page'] > 1 && ! empty($table['totals'])],
            'summary' => array_map($line, [...($first && isset($report['summary']) ? $report['summary']($f) : []), ...$totals]),
            'sections' => $first && isset($report['sections']) ? array_values(array_filter($report['sections']($f), fn ($s) => ! empty($s['rows']) || ! empty($s['lines']))) : [],
            'data' => array_map(fn ($r) => ['subtitle' => implode("\n", array_map($ltr, array_filter((array) ($r['subtitle'] ?? [])))),
                'cells' => array_values(array_map($line, array_filter($r['cells'] ?? [], fn ($c) => $c[1] !== null && $c[1] !== '')))] + $r, $rows),
            'meta' => $meta,
        ]);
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
