<?php

namespace App\Api\Records;

use App\BillOfMaterial;
use App\ChartOfAccount;
use App\FixedAsset;
use App\FixedAssetCategory;
use App\Http\Controllers\FixedAssets\FixedAssetCategoryController;
use App\Http\Controllers\FixedAssets\FixedAssetController;
use App\Http\Controllers\Manufacturing\ManufacturingController;
use App\Http\Controllers\Manufacturing\WorkOrderController;
use App\Http\Controllers\VanSalesTripController;
use App\Http\Controllers\VanSalesVehicleController;
use App\Unit;
use App\User;
use App\Utils\VanSalesUtil;
use App\VanSalesTrip;
use App\VanSalesVehicle;
use App\WorkOrder;

/** Manufacturing, fixed assets and van sales. */
class Operations extends Area
{
    public function modules(): array
    {
        return [
            'boms' => $this->boms(),
            'work-orders' => $this->workOrders(),
            'assets' => $this->assets(),
            'asset-categories' => $this->assetCategories(),
            'van-trips' => $this->trips(),
            'vehicles' => $this->vehicles(),
        ];
    }

    private function boms(): array
    {
        return [
            'title' => __('manufacturing.bill_of_materials'), 'add_title' => __('manufacturing.add_bom'), 'icon' => 'recipe', 'path' => '/manufacturing/boms', 'create_path' => '/manufacturing/boms/create', 'needs' => 'manufacturing',
            'view' => 'manufacturing.view', 'create' => 'manufacturing.manage', 'edit' => 'manufacturing.manage', 'delete' => 'manufacturing.manage', 'ajax' => false,
            'delete_if' => fn ($m) => ! WorkOrder::where('bill_of_material_id', $m->id)->exists(),
            'query' => fn () => BillOfMaterial::where('bill_of_materials.business_id', $this->b())->join('products as p', 'p.id', '=', 'bill_of_materials.product_id')
                ->select('bill_of_materials.*', 'p.name as product_name')->with(['product', 'variation.product_variation', 'unit'])->orderBy('p.name'),
            'search' => ['p.name', 'p.sku'],
            'row' => fn ($m) => ['title' => $this->itemName($m), 'subtitle' => __('manufacturing.version').' '.$m->version, 'tag' => trim($this->qty($m->output_quantity).' '.($m->unit->short_name ?? '')), 'status' => $this->active($m->is_active)],
            'detail' => fn ($m) => [$this->table(__('manufacturing.raw_materials'), $m->items()->with(['raw_material_product.unit', 'raw_material_variation.product_variation'])->get()->map(fn ($i) => [
                'title' => $this->material($i), 'value' => trim($this->qty($i->quantity_required).' '.($i->raw_material_product->unit->short_name ?? '')), 'type' => 'text',
                'subtitle' => (float) $i->wastage_percent ? __('manufacturing.wastage_percent').': '.$this->qty($i->wastage_percent) : null,
            ]))],
            'fields' => fn ($m) => [
                $m ? null : $this->field('lines', 'product', __('manufacturing.finished_product'), ['required' => true, 'products' => true, 'one' => true, 'columns' => []]),
                $this->number('output_quantity', __('manufacturing.output_quantity'), ['required' => true, 'min' => 0.0001, 'default' => 1]),
                $this->select('unit_id', __('manufacturing.unit'), $this->names(Unit::class, 'actual_name')),
                $m ? $this->yesNo('is_active', __('manufacturing.is_active')) : null,
                $this->field('lines', 'items', __('manufacturing.raw_materials'), ['required' => true, 'products' => true, 'columns' => [
                    $this->number('quantity', __('manufacturing.quantity_required'), ['required' => true, 'min' => 0.0001, 'default' => 1]),
                    $this->number('wastage_percent', __('manufacturing.wastage_percent'), ['default' => 0]),
                ], 'value' => $m ? $m->items()->with(['raw_material_product.unit', 'raw_material_variation.product_variation'])->get()->map(fn ($i) => ['line_id' => $i->id, 'variation_id' => $i->raw_material_variation_id, 'name' => $this->material($i),
                    'unit' => $i->raw_material_product->unit->short_name ?? '', 'quantity' => (float) $i->quantity_required, 'wastage_percent' => (float) $i->wastage_percent])->all() : []]),
            ],
            'form' => fn ($v) => (isset($v['product'][0]) ? ['product_id' => $v['product'][0]['variation']->product_id, 'variation_id' => $v['product'][0]['variation_id']] : [])
                + ['items' => array_map(fn ($l) => ['raw_material_product_id' => $l['variation']->product_id, 'raw_material_variation_id' => $l['variation_id'], 'quantity_required' => $l['quantity'], 'wastage_percent' => $l['wastage_percent'] ?? 0], $v['items'])]
                + array_diff_key($v, ['product' => 1]),
            'store' => [ManufacturingController::class, 'store'], 'update' => [ManufacturingController::class, 'update'], 'destroy' => [ManufacturingController::class, 'destroy'],
            'actions' => fn ($m) => [$m->is_active && $this->can('work_order.create') ? ['key' => 'produce', 'label' => __('manufacturing.create_work_order'), 'icon' => 'factory', 'style' => 'primary', 'route' => '/records/work-orders/new?bill_of_material_id='.$m->id] : null],
        ];
    }

    private function material($i): string
    {
        return $this->itemName((object) ['product' => $i->raw_material_product, 'variation' => $i->raw_material_variation]);
    }

    private function workOrders(): array
    {
        return [
            'title' => __('manufacturing.work_orders'), 'add_title' => __('manufacturing.add_work_order'), 'icon' => 'factory', 'path' => '/manufacturing/work-orders', 'create_path' => '/manufacturing/work-orders/create', 'needs' => 'manufacturing',
            'view' => 'work_order.view', 'create' => 'work_order.create', 'ajax' => false, 'related' => ['boms'],
            'query' => fn () => $this->here(WorkOrder::where('work_orders.business_id', $this->b()), 'work_orders.location_id')
                ->join('bill_of_materials as b', 'b.id', '=', 'work_orders.bill_of_material_id')->join('products as p', 'p.id', '=', 'b.product_id')
                ->select('work_orders.*', 'p.name as product_name')->with('location')->orderByDesc('work_orders.id'),
            'search' => ['p.name', 'work_orders.ref_no'], 'date' => 'work_orders.planned_date',
            'filters' => fn () => [
                $this->select('status', __('manufacturing.status'), collect(['planned', 'in_progress', 'completed', 'cancelled'])->mapWithKeys(fn ($s) => [$s => __('manufacturing.status_'.$s)]), ['column' => 'work_orders.status']),
                $this->select('location_id', __('manufacturing.location'), $this->locations(), ['column' => 'work_orders.location_id']),
            ],
            'row' => fn ($w) => ['title' => $w->product_name, 'subtitle' => implode(' · ', array_filter([$w->ref_no, $w->location->name ?? null])), 'date' => $w->planned_date ? substr((string) $w->planned_date, 0, 10) : null, 'tag' => $this->qty($w->planned_quantity),
                'status' => $this->status($w->status, __('manufacturing.status_'.$w->status), ['planned' => 'warning', 'in_progress' => 'info', 'completed' => 'success', 'cancelled' => 'danger'][$w->status] ?? 'muted')],
            'detail' => fn ($w) => [
                self::facts(null, [
                    [__('manufacturing.planned_quantity'), $w->planned_quantity, 'number'], $w->status == 'completed' ? [__('manufacturing.produced_quantity'), $w->produced_quantity, 'number'] : null,
                    [__('manufacturing.planned_date'), $w->planned_date, 'date'], [__('manufacturing.notes'), $w->notes],
                ]),
                $w->material_consumptions->isNotEmpty()
                    ? $this->table(__('manufacturing.materials_consumed'), $w->material_consumptions->map(fn ($c) => ['title' => $this->material($c), 'value' => (float) $c->quantity_consumed, 'type' => 'number']))
                    : $this->table(__('manufacturing.raw_materials'), $w->bill_of_material->items->map(fn ($i) => ['title' => $this->material($i), 'type' => 'number',
                        'value' => (float) $i->requiredQuantityFor((float) $w->planned_quantity / max((float) $w->bill_of_material->output_quantity, 0.0001))])),
            ],
            'fields' => fn () => [
                $this->select('bill_of_material_id', __('manufacturing.finished_product'), BillOfMaterial::forDropdown($this->b()), ['required' => true]), $this->location(),
                $this->number('planned_quantity', __('manufacturing.planned_quantity'), ['required' => true, 'min' => 0.0001, 'default' => 1]),
                $this->date('planned_date', __('manufacturing.planned_date'), ['default' => now()]), $this->note('notes', __('manufacturing.notes')),
            ],
            'store' => [WorkOrderController::class, 'store'],
            'actions' => fn ($w) => [
                $w->status == 'planned' && $this->can('work_order.create') ? ['key' => 'start', 'label' => __('manufacturing.start_work_order'), 'icon' => 'play', 'style' => 'primary',
                    'call' => fn ($request) => app(WorkOrderController::class)->start($request, $w->id)] : null,
                in_array($w->status, ['planned', 'in_progress']) && $this->can('work_order.complete') ? ['key' => 'complete', 'label' => __('manufacturing.complete_production'), 'icon' => 'done', 'style' => $w->status == 'in_progress' ? 'primary' : 'normal',
                    'fields' => [$this->number('produced_quantity', __('manufacturing.produced_quantity'), ['required' => true, 'min' => 0.0001, 'value' => $w->planned_quantity])],
                    'call' => fn ($request) => app(WorkOrderController::class)->complete($request, $w->id)] : null,
                in_array($w->status, ['planned', 'in_progress']) && $this->can('work_order.create') ? ['key' => 'cancel', 'label' => __('manufacturing.cancel_work_order'), 'icon' => 'reject', 'style' => 'danger', 'confirm' => __('manufacturing.confirm_cancel_work_order'),
                    'call' => fn ($request) => app(WorkOrderController::class)->cancel($request, $w->id)] : null,
            ],
        ];
    }

    private function glAccounts()
    {
        return ChartOfAccount::forDropdown($this->b());
    }

    private function assets(): array
    {
        $accounts = ['asset_account' => 'asset_account_id', 'depreciation_account' => 'depreciation_account_id', 'accumulated_depreciation_account' => 'accumulated_depreciation_account_id'];

        return [
            'title' => __('fixed_asset.fixed_assets'), 'add_title' => __('fixed_asset.add_asset'), 'icon' => 'asset', 'path' => '/fixed-assets/assets', 'create_path' => '/fixed-assets/assets/create', 'needs' => 'fixed_assets',
            'view' => 'fixed_asset.view', 'create' => 'fixed_asset.manage', 'edit' => 'fixed_asset.manage', 'edit_if' => fn ($a) => $a->status != 'disposed', 'ajax' => false, 'related' => ['asset-categories'],
            'query' => fn () => $this->here(FixedAsset::where('business_id', $this->b()), 'location_id', true)->with(['category', 'location'])->orderByDesc('id'), 'search' => ['name', 'code'],
            'filters' => fn () => [
                $this->select('fixed_asset_category_id', __('fixed_asset.category'), $this->names(FixedAssetCategory::class), ['column' => 'fixed_asset_category_id']),
                $this->select('status', __('fixed_asset.status'), ['active' => __('fixed_asset.status_active'), 'disposed' => __('fixed_asset.status_disposed')], ['column' => 'status']),
            ],
            'row' => fn ($a) => ['title' => $a->name, 'subtitle' => implode(' · ', array_filter([$a->code, $a->category->name ?? null, $a->location->name ?? null])), 'amount' => (float) $a->net_book_value,
                'status' => $this->status($a->status, __('fixed_asset.status_'.$a->status), $a->status == 'active' ? 'success' : 'muted')],
            'detail' => fn ($a) => [
                self::facts(null, [
                    [__('fixed_asset.purchase_date'), $a->purchase_date, 'date'], [__('fixed_asset.purchase_cost'), $a->purchase_cost, 'money'], [__('fixed_asset.salvage_value'), $a->salvage_value, 'money'],
                    [__('fixed_asset.useful_life_months'), $a->useful_life_months, 'number'], [__('fixed_asset.accumulated_depreciation'), $a->accumulated_depreciation, 'money'], [__('fixed_asset.net_book_value'), $a->net_book_value, 'money'],
                    [__('fixed_asset.disposed_date'), $a->disposed_date, 'date'], $a->status == 'disposed' ? [__('fixed_asset.disposed_amount'), $a->disposed_amount, 'money'] : null, [__('fixed_asset.disposal_account'), $a->disposal_account->name ?? null],
                ]),
                $this->table(__('fixed_asset.depreciation_history'), $a->depreciation_entries->reverse()->map(fn ($d) => ['title' => $this->api->day($d->depreciation_date), 'value' => (float) $d->amount])),
            ],
            'fields' => fn ($a) => array_merge([
                $this->text('name', __('fixed_asset.name'), ['required' => true]), $this->text('code', __('fixed_asset.code')),
                $this->select('fixed_asset_category_id', __('fixed_asset.category'), $this->names(FixedAssetCategory::class)), $this->location(['required' => false]),
                $a ? null : $this->date('purchase_date', __('fixed_asset.purchase_date'), ['required' => true, 'default' => now()]),
                $a ? null : $this->number('purchase_cost', __('fixed_asset.purchase_cost'), ['required' => true, 'min' => 0.01]),
                $this->number('salvage_value', __('fixed_asset.salvage_value'), ['default' => 0]), $this->number('useful_life_months', __('fixed_asset.useful_life_months'), ['required' => true, 'min' => 1]),
            ], ChartOfAccount::where('business_id', $this->b())->exists() ? array_map(fn ($label, $key) => $this->select($key, __('fixed_asset.'.$label), $this->glAccounts()), array_keys($accounts), $accounts) : []),
            'form' => fn ($v) => ['useful_life_months' => (int) $v['useful_life_months']] + $v,
            'store' => [FixedAssetController::class, 'store'], 'update' => [FixedAssetController::class, 'update'],
            'actions' => fn ($a) => [$a->status == 'active' && $this->can('fixed_asset.manage') ? ['key' => 'dispose', 'label' => __('fixed_asset.dispose_asset'), 'icon' => 'reject', 'style' => 'danger',
                'fields' => [
                    $this->date('disposed_date', __('fixed_asset.disposed_date'), ['required' => true, 'value' => now()]), $this->number('disposed_amount', __('fixed_asset.disposed_amount'), ['value' => 0]),
                    app(\App\Utils\FixedAssetUtil::class)->glEnabled($this->b()) ? $this->select('disposal_account_id', __('fixed_asset.disposal_account'), ChartOfAccount::forDropdownByCategory($this->b(), 'asset'), ['help' => __('fixed_asset.disposal_gl_help')]) : null,
                ],
                'call' => fn ($request) => app(FixedAssetController::class)->dispose($request, $a->id)] : null],
        ];
    }

    private function assetCategories(): array
    {
        return [
            'title' => __('fixed_asset.categories'), 'add_title' => __('fixed_asset.add_category'), 'icon' => 'category', 'path' => '/fixed-assets/categories', 'needs' => 'fixed_assets',
            'view' => 'fixed_asset.manage', 'create' => 'fixed_asset.manage', 'edit' => 'fixed_asset.manage', 'delete' => 'fixed_asset.manage',
            'query' => fn () => FixedAssetCategory::where('business_id', $this->b())->withCount('assets')->orderBy('name'), 'search' => ['name'],
            'row' => fn ($c) => ['title' => $c->name, 'subtitle' => __('fixed_asset.all_assets').': '.$c->assets_count],
            'fields' => fn () => array_merge([$this->name(__('fixed_asset.category_name'))], array_map(fn ($k) => $this->select($k.'_id', __('fixed_asset.'.$k), $this->glAccounts()),
                ChartOfAccount::where('business_id', $this->b())->exists() ? ['default_asset_account', 'default_depreciation_account', 'default_accumulated_depreciation_account'] : [])),
            'store' => [FixedAssetCategoryController::class, 'store'], 'update' => [FixedAssetCategoryController::class, 'update'], 'destroy' => [FixedAssetCategoryController::class, 'destroy'],
        ];
    }

    private function trips(): array
    {
        $statuses = fn () => collect(['out', 'pending_approval', 'closed', 'rejected'])->mapWithKeys(fn ($s) => [$s => __('van_sales.status_'.$s)]);

        return [
            'title' => __('van_sales.trips'), 'add_title' => __('van_sales.start_trip'), 'icon' => 'route', 'path' => '/van-sales-trips', 'create_path' => '/van-sales-trips/create',
            'view' => ['van_sales.access', 'van_sales.manage'], 'create' => ['van_sales.access', 'van_sales.manage'], 'ajax' => false, 'related' => ['vehicles'],
            'query' => fn () => VanSalesTrip::where('van_sales_trips.business_id', $this->b())->when(! $this->can('van_sales.manage'), fn ($q) => $q->where('rep_id', auth()->id()))
                ->with(['vehicle', 'rep', 'source_location'])->orderByDesc('van_sales_trips.id'),
            'date' => 'started_at',
            'filters' => fn () => [$this->select('status', __('sale.status'), $statuses(), ['column' => 'status'])],
            'row' => fn ($t) => ['title' => $t->vehicle->name ?? '', 'subtitle' => implode(' · ', array_filter([$t->rep->user_full_name ?? null, $t->source_location->name ?? null])), 'date' => $t->started_at?->format('Y-m-d H:i'),
                'status' => $this->status($t->status, $statuses()[$t->status] ?? $t->status, ['out' => 'info', 'pending_approval' => 'warning', 'closed' => 'success', 'rejected' => 'danger'][$t->status] ?? 'muted')],
            'detail' => fn ($t) => $this->trip($t),
            'fields' => function () {
                $vans = VanSalesVehicle::where('business_id', $this->b())->pluck('location_id')->all();
                $from = array_diff_key($this->locations(), array_flip($vans));

                return [
                    $this->select('van_sales_vehicle_id', __('van_sales.vehicle'), VanSalesVehicle::forDropdown($this->b()), ['required' => true]),
                    $this->select('rep_id', __('van_sales.rep'), User::allUsersDropdown($this->b(), false), ['required' => true, 'default' => auth()->id()]),
                    $this->select('source_location_id', __('van_sales.source_location'), $from, ['required' => true, 'default' => count($from) == 1 ? array_key_first($from) : null]),
                    $this->number('opening_cash', __('van_sales.opening_cash'), ['default' => 0]),
                    $this->field('lines', 'products', __('van_sales.loadout_products'), ['required' => true, 'products' => true, 'stock_only' => true, 'location_field' => 'source_location_id',
                        'columns' => [$this->number('quantity', __('van_sales.quantity'), ['required' => true, 'min' => 0.0001, 'default' => 1])]]),
                ];
            },
            'form' => fn ($v) => ['products' => array_map(fn ($l) => ['product_id' => $l['variation']->product_id, 'variation_id' => $l['variation_id'], 'quantity' => $l['quantity']], $v['products'])] + $v,
            'store' => [VanSalesTripController::class, 'store'],
            'actions' => fn ($t) => [
                $t->status == 'out' ? $this->closeTrip($t) : null,
                $t->status == 'pending_approval' && $this->can('van_sales.approve') ? ['key' => 'approve', 'label' => __('van_sales.approve'), 'icon' => 'approve', 'style' => 'primary',
                    'fields' => [$this->note('manager_note', __('van_sales.manager_note'))], 'call' => fn ($request) => app(VanSalesTripController::class)->approve($request, $t->id)] : null,
                $t->status == 'pending_approval' && $this->can('van_sales.approve') ? ['key' => 'reject', 'label' => __('van_sales.reject'), 'icon' => 'reject', 'style' => 'danger',
                    'fields' => [$this->note('manager_note', __('van_sales.manager_note'))], 'call' => fn ($request) => app(VanSalesTripController::class)->reject($request, $t->id)] : null,
            ],
        ];
    }

    private function trip($t): array
    {
        $open = $t->status == 'out';

        return [
            self::facts(null, [
                [__('van_sales.opening_cash'), $t->opening_cash, 'money'], $open ? null : [__('van_sales.counted_cash'), $t->proposed_closing_cash, 'money'], [__('van_sales.closing_cash'), $t->closing_cash, 'money'],
                [__('van_sales.closed_at'), $t->closed_at, 'datetime'], [__('van_sales.approved_by'), $t->approver->user_full_name ?? null], [__('van_sales.rep_note'), $t->rep_note], [__('van_sales.manager_note'), $t->manager_note],
            ]),
            $this->table(__('van_sales.reconciliation'), collect(app(VanSalesUtil::class)->getTripReconciliation($t))->map(fn ($l) => ['title' => $l['product_name'],
                'subtitle' => __('van_sales.qty_loaded').': '.$this->qty($l['qty_loaded']).' · '.__('van_sales.qty_sold').': '.$this->qty($l['qty_sold']), 'value' => $open ? $l['qty_remaining'] : null, 'type' => 'number'])),
            $this->table(__('van_sales.rep_submitted_returns'), $t->return_lines()->with('product')->get()->map(fn ($l) => ['title' => $l->product->name ?? '', 'value' => (float) $l->qty_returned, 'type' => 'number'])),
            $this->table(__('van_sales.sales_during_trip'), $t->sales()->with('contact')->orderByDesc('id')->get()->map(fn ($s) => ['title' => $s->invoice_no, 'subtitle' => $this->contactName($s->contact), 'value' => (float) $s->final_total,
                'status' => $this->paid($s->payment_status), 'route' => '/sales/'.$s->id])),
        ];
    }

    /** The rep counts the cash and what is left on the van; a manager then approves. */
    private function closeTrip($t): array
    {
        $loaded = $t->transfer_out ? $t->transfer_out->sell_lines()->with(['product.unit', 'variations.product_variation'])->get()->keyBy('variation_id') : collect();

        return [
            'key' => 'submit', 'label' => __('van_sales.submit_for_approval'), 'icon' => 'done', 'style' => 'primary',
            'fields' => [
                $this->number('counted_cash', __('van_sales.counted_cash'), ['required' => true]),
                $this->field('lines', 'returns', __('van_sales.qty_returned_counted'), ['products' => true, 'fixed' => true, 'columns' => [$this->number('quantity', __('van_sales.qty_returned_counted'), ['required' => true])],
                    'value' => collect(app(VanSalesUtil::class)->getTripReconciliation($t))->map(fn ($l) => ['line_id' => null, 'variation_id' => $l['variation_id'], 'name' => isset($loaded[$l['variation_id']]) ? $this->itemName($loaded[$l['variation_id']]) : $l['product_name'],
                        'unit' => $loaded[$l['variation_id']]->product->unit->short_name ?? '', 'quantity' => $l['qty_remaining'], 'most' => $l['qty_remaining']])->values()->all()]),
                $this->note('rep_note', __('van_sales.rep_note')),
            ],
            'form' => fn ($v) => ['returns' => array_map(fn ($l) => ['product_id' => $l['variation']->product_id, 'variation_id' => $l['variation_id'], 'qty_returned' => $l['quantity']], $v['returns'])] + $v,
            'call' => fn ($request) => app(VanSalesTripController::class)->submitForApproval($request, $t->id),
        ];
    }

    private function vehicles(): array
    {
        return [
            'title' => __('van_sales.vehicles'), 'add_title' => __('van_sales.add_vehicle'), 'icon' => 'van', 'path' => '/van-sales-vehicles',
            'view' => 'van_sales.manage', 'create' => 'van_sales.manage', 'edit' => 'van_sales.manage',
            'query' => fn () => VanSalesVehicle::where('business_id', $this->b())->orderBy('name'), 'search' => ['name', 'plate_number'],
            'row' => fn ($v) => ['title' => $v->name, 'subtitle' => implode(' · ', array_filter([$v->plate_number, $v->notes])), 'status' => $this->active($v->is_active)],
            'fields' => fn ($v) => [$this->name(__('van_sales.name')), $this->text('plate_number', __('van_sales.plate_number')), $this->note('notes', __('van_sales.notes')), $v ? $this->yesNo('is_active', __('van_sales.active')) : null],
            'store' => [VanSalesVehicleController::class, 'store'], 'update' => [VanSalesVehicleController::class, 'update'],
        ];
    }
}
