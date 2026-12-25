<?php

namespace App\Api\Records;

use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\CombinedPurchaseReturnController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseRequisitionController;
use App\Http\Controllers\PurchaseReturnController;
use App\TaxRate;
use App\Transaction;
use App\Utils\Util;
use Illuminate\Http\Request;

/** What comes before and after a purchase: requisitions, orders and returns. */
class Purchasing extends Area
{
    public function modules(): array
    {
        return [
            'purchase-requisitions' => $this->requisitions(),
            'purchase-orders' => $this->orders(),
            'purchase-returns' => $this->returns(),
        ];
    }

    private function docs(string $type)
    {
        return $this->here(Transaction::where('business_id', $this->b())->where('type', $type))->with(['contact:id,name,supplier_business_name', 'location:id,name'])->orderByDesc('transaction_date');
    }

    private function setting(string $name): bool
    {
        $settings = session('business.common_settings');

        return ! empty((is_string($settings) ? json_decode($settings, true) : $settings)[$name]);
    }

    private function lines($t)
    {
        return $t->purchase_lines()->with(['product.unit', 'variations.product_variation', 'sub_unit'])->get();
    }

    private function orderStatus(?string $status): array
    {
        return $this->status($status, Transaction::sales_order_statuses(true)[$status] ?? (string) $status, ['ordered' => 'info', 'partial' => 'warning', 'completed' => 'success'][$status] ?? 'muted');
    }

    private function unit($l): ?string
    {
        return $l->sub_unit->short_name ?? ($l->product->unit->short_name ?? null);
    }

    private function left($l): ?string
    {
        return $l->po_quantity_purchased > 0 ? __('lang_v1.quantity_remaining').': '.$this->qty(max($l->quantity - $l->po_quantity_purchased, 0) / $this->unitsIn($l)) : null;
    }

    private function filterFields(): array
    {
        return [
            $this->select('status', __('sale.status'), Transaction::sales_order_statuses(true), ['column' => 'status']),
            $this->select('location_id', __('purchase.business_location'), $this->locations(), ['column' => 'location_id']),
        ];
    }

    // ---------------------------------------------------------------- requisitions

    private function requisitions(): array
    {
        return [
            'title' => __('lang_v1.purchase_requisition'), 'add_title' => __('lang_v1.add_purchase_requisition'), 'icon' => 'document', 'path' => '/purchase-requisition', 'create_path' => '/purchase-requisition/create',
            'on' => fn () => $this->setting('enable_purchase_requisition'),
            'view' => ['purchase_requisition.view_all', 'purchase_requisition.view_own'], 'create' => 'purchase_requisition.create', 'delete' => 'purchase_requisition.delete',
            'query' => fn () => $this->docs('purchase_requisition')->when(! $this->can('purchase_requisition.view_all'), fn ($q) => $q->where('created_by', auth()->id())),
            'search' => ['ref_no'], 'date' => 'transaction_date', 'filters' => fn () => $this->filterFields(),
            'row' => fn ($t) => [
                'title' => $t->ref_no, 'subtitle' => $t->location->name ?? null, 'date' => (string) $t->transaction_date, 'status' => $this->orderStatus($t->status),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [[__('messages.date'), $t->transaction_date, 'datetime'], [__('lang_v1.required_by_date'), $t->delivery_date, 'datetime'], [__('lang_v1.added_by'), $t->sales_person->user_full_name ?? null]]),
                $this->table(__('sale.products'), $this->lines($t)->map(fn ($l) => ['title' => $this->itemName($l), 'qty' => (float) $l->quantity, 'unit' => $this->unit($l), 'subtitle' => $this->left($l)])),
            ],
            'fields' => fn () => [
                $this->location(),
                $this->field('datetime', 'delivery_date', __('lang_v1.required_by_date')),
                $this->field('lines', 'products', __('sale.products'), [
                    'required' => true, 'products' => true, 'location_field' => 'location_id',
                    'columns' => [$this->number('quantity', __('sale.qty'), ['required' => true, 'min' => 0.0001, 'default' => 1])], 'value' => [],
                ]),
            ],
            'form' => fn ($v) => [
                'location_id' => $v['location_id'], 'delivery_date' => empty($v['delivery_date']) ? '' : $this->api->when($v['delivery_date']),
                'purchases' => array_map(fn ($l) => ['product_id' => $l['variation']->product_id, 'variation_id' => $l['variation_id'], 'quantity' => $l['quantity']], $v['products']),
            ],
            'store' => [PurchaseRequisitionController::class, 'store'], 'destroy' => [PurchaseRequisitionController::class, 'destroy'],
        ];
    }

    // ---------------------------------------------------------------- orders

    private function foreign($t = null): bool
    {
        return session('business.purchase_in_diff_currency') == 1 || ($t && ! in_array((float) $t->exchange_rate, [0.0, 1.0], true));
    }

    private function orders(): array
    {
        $statuses = Transaction::sales_order_statuses(true);

        return [
            'title' => __('lang_v1.purchase_order'), 'add_title' => __('lang_v1.add_purchase_order'), 'icon' => 'order', 'path' => '/purchase-order', 'create_path' => '/purchase-order/create',
            'on' => fn () => $this->setting('enable_purchase_order'),
            'view' => ['purchase_order.view_all', 'purchase_order.view_own'], 'create' => $this->foreign() ? false : 'purchase_order.create',
            'edit' => 'purchase_order.update', 'delete' => 'purchase_order.delete', 'edit_if' => fn ($t) => $this->open($t) && ! $this->foreign($t),
            'query' => fn () => $this->docs('purchase_order')->when(! $this->can('purchase_order.view_all'), fn ($q) => $q->where('created_by', auth()->id())),
            'search' => ['ref_no'], 'date' => 'transaction_date', 'filters' => fn () => $this->filterFields(),
            'row' => fn ($t) => [
                'title' => $t->ref_no, 'subtitle' => $this->contactName($t->contact), 'date' => (string) $t->transaction_date, 'amount' => (float) $t->final_total, 'status' => $this->orderStatus($t->status),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [
                    [__('messages.date'), $t->transaction_date, 'datetime'], [__('purchase.business_location'), $t->location->name ?? null],
                    [__('lang_v1.delivery_date'), $t->delivery_date, 'datetime'], [__('lang_v1.added_by'), $t->sales_person->user_full_name ?? null], [__('purchase.additional_notes'), $t->additional_notes],
                ]),
                $this->table(__('sale.products'), $this->lines($t)->map(fn ($l) => [
                    'title' => $this->itemName($l), 'qty' => (float) $l->quantity / $this->unitsIn($l), 'unit' => $this->unit($l), 'price' => (float) $l->purchase_price_inc_tax * $this->unitsIn($l),
                    'value' => (float) $l->quantity * (float) $l->purchase_price_inc_tax, 'subtitle' => $this->left($l),
                ])),
                self::facts(__('sale.total'), [
                    [__('purchase.net_total_amount'), $t->total_before_tax, 'money'],
                    (float) $t->discount_amount > 0 ? [__('sale.discount'), $t->discount_amount, $t->discount_type == 'percentage' ? 'percent' : 'money'] : null,
                    (float) $t->tax_amount > 0 ? [__('purchase.purchase_tax'), $t->tax_amount, 'money'] : null,
                    (float) $t->shipping_charges > 0 ? [__('sale.shipping_charges'), $t->shipping_charges, 'money'] : null, [__('purchase.purchase_total'), $t->final_total, 'money'],
                ]),
                $this->shipping($t),
            ],
            'fields' => fn ($t) => [
                $this->field('contact', 'contact_id', __('purchase.supplier'), ['contact_type' => 'supplier', 'required' => true, 'name' => $t ? $this->contactName($t->contact) : null]),
                $this->location(['readonly' => (bool) $t] + ($t ? ['value' => $t->location_id] : [])),
                $this->text('ref_no', __('purchase.ref_no'), ['help' => __('lang_v1.leave_empty_to_autogenerate')]),
                $this->field('datetime', 'transaction_date', __('messages.date'), ['required' => true, 'default' => now()]),
                $this->field('datetime', 'delivery_date', __('lang_v1.delivery_date')),
                $this->field('lines', 'products', __('sale.products'), [
                    'required' => true, 'products' => true, 'location_field' => 'location_id', 'price_as' => 'purchase',
                    'columns' => [
                        $this->number('quantity', __('sale.qty'), ['required' => true, 'min' => 0.0001, 'default' => 1]),
                        $this->number('unit_price', __('purchase.unit_cost_before_tax'), ['required' => true, 'as' => 'money', 'from' => 'purchase_price']),
                        $this->number('discount_percent', __('lang_v1.discount_percent')),
                    ],
                    'value' => $t ? $this->lines($t)->map(fn ($l) => [
                        'line_id' => $l->id, 'variation_id' => $l->variation_id, 'name' => $this->itemName($l), 'unit' => $this->unit($l), 'quantity' => (float) $l->quantity / $this->unitsIn($l),
                        'unit_price' => (float) $l->pp_without_discount * $this->unitsIn($l), 'discount_percent' => (float) $l->discount_percent,
                    ])->all() : [],
                ]),
                $this->select('discount_type', __('purchase.discount_type'), ['fixed' => __('lang_v1.fixed'), 'percentage' => __('lang_v1.percentage')]),
                $this->number('discount_amount', __('purchase.discount_amount'), ['when' => ['discount_type', ['fixed', 'percentage']]]),
                $this->number('shipping_charges', __('purchase.additional_shipping_charges')),
                $this->note('shipping_address', __('lang_v1.shipping_address')),
                $this->note('additional_notes', __('purchase.additional_notes')),
            ],
            'form' => fn ($v, $t) => $this->orderForm($v, $t),
            'store' => [PurchaseOrderController::class, 'store'], 'update' => [PurchaseOrderController::class, 'update'], 'destroy' => [PurchaseOrderController::class, 'destroy'],
            'actions' => fn ($t) => [
                $this->receiveAction($t),
                ! $this->isAdmin() || $t->status == 'completed' ? null : [
                    'key' => 'status', 'label' => __('lang_v1.edit_status'), 'icon' => 'status',
                    'fields' => [$this->select('status', __('sale.status'), $statuses, ['required' => true, 'value' => $t->status])],
                    'call' => fn ($request) => app(PurchaseOrderController::class)->postEditPurchaseOrderStatus($request, $t->id),
                ],
                $this->shippingAction($t),
            ],
        ];
    }

    /** The purchase form's fields for these lines, worked out as for a purchase from the app. */
    private function purchase(array $v, array $lines, $t = null): array
    {
        return app(InventoryController::class)->purchaseForm(Request::create('/', 'POST', ['lines' => $lines] + $v), $t);
    }

    private function orderForm(array $v, $t): array
    {
        $lines = array_map(fn ($l) => ['id' => $l['line_id'], 'variation_id' => $l['variation_id'], 'quantity' => $l['quantity'], 'purchase_price' => $l['unit_price'], 'discount_percent' => $l['discount_percent'] ?? 0], $v['products']);
        $form = ['transaction_date' => $this->api->when($v['transaction_date']), 'delivery_date' => empty($v['delivery_date']) ? '' : $this->api->when($v['delivery_date']),
            'ref_no' => $v['ref_no'] ?? ($t->ref_no ?? ''), 'location_id' => $v['location_id'], 'shipping_address' => $v['shipping_address'] ?? ''] + $this->purchase($v, $lines, $t) + ['tax_id' => $t->tax_id ?? ''];
        if ($t) {
            foreach (['pay_term_number', 'pay_term_type', 'shipping_details', 'shipping_status', 'delivered_to', 'purchase_requisition_ids',
                'shipping_custom_field_1', 'shipping_custom_field_2', 'shipping_custom_field_3', 'shipping_custom_field_4', 'shipping_custom_field_5'] as $key) {
                $form[$key] = $t->{$key};
            }
            foreach (range(1, 4) as $i) {
                $form['additional_expense_key_'.$i] = $t->{'additional_expense_key_'.$i};
                $form['additional_expense_value_'.$i] = (float) $t->{'additional_expense_value_'.$i};
            }
        }

        return $form;
    }

    /** A purchase of what has arrived of an order. */
    private function receiveAction($t): ?array
    {
        if ($t->status == 'completed' || ! $this->can('purchase.create') || $this->foreign($t)) {
            return null;
        }
        $lines = $this->lines($t)->filter(fn ($l) => $l->quantity > $l->po_quantity_purchased);

        return $lines->isEmpty() ? null : [
            'key' => 'receive', 'label' => __('purchase.add_purchase'), 'icon' => 'done', 'style' => 'primary',
            'fields' => [
                $this->text('ref_no', __('purchase.ref_no'), ['help' => __('lang_v1.leave_empty_to_autogenerate')]),
                $this->field('datetime', 'transaction_date', __('messages.date'), ['required' => true, 'value' => now()]),
                $this->select('status', __('purchase.purchase_status'), ['received' => __('lang_v1.received'), 'pending' => __('lang_v1.pending'), 'ordered' => __('lang_v1.ordered')], ['required' => true, 'value' => 'received']),
                $this->field('lines', 'products', __('sale.products'), [
                    'required' => true, 'products' => true, 'fixed' => true, 'price_as' => 'purchase',
                    'columns' => [$this->number('quantity', __('sale.qty'), ['value' => 0]), $this->number('unit_price', __('purchase.unit_cost_before_tax'), ['required' => true, 'as' => 'money'])],
                    // in the product's own unit, as a new purchase from the app
                    'value' => $lines->map(fn ($l) => [
                        'line_id' => $l->id, 'variation_id' => $l->variation_id, 'name' => $this->itemName($l), 'unit' => $l->product->unit->short_name ?? null,
                        'most' => (float) $l->quantity - (float) $l->po_quantity_purchased, 'quantity' => (float) $l->quantity - (float) $l->po_quantity_purchased, 'unit_price' => (float) $l->purchase_price,
                    ])->values()->all(),
                ]),
            ],
            'form' => function ($v) use ($t, $lines) {
                $old = $lines->keyBy('id');
                $rows = [];
                foreach ($v['products'] as $r) {
                    $l = $old->get($r['line_id']);
                    if ($l && (float) $r['quantity'] > 0) {
                        if ($r['quantity'] > $l->quantity - $l->po_quantity_purchased + 0.0001) {
                            throw new \InvalidArgumentException($this->itemName($l).': '.__('lang_v1.quantity_remaining').' '.$this->qty($l->quantity - $l->po_quantity_purchased));
                        }
                        $rows[] = ['variation_id' => $r['variation_id'], 'quantity' => $r['quantity'], 'purchase_price' => $r['unit_price'], 'purchase_order_line_id' => $l->id];
                    }
                }
                if (empty($rows)) {
                    throw new \InvalidArgumentException(__('lang_v1.error_return_no_lines'));
                }
                $first = $t->status == 'ordered';

                return ['ref_no' => $v['ref_no'] ?? '', 'transaction_date' => $this->api->when($v['transaction_date']), 'location_id' => $t->location_id, 'purchase_order_ids' => [$t->id], 'tax_id' => '',
                    'payment' => [['amount' => 0.0, 'method' => 'cash', 'account_id' => null, 'paid_on' => $this->api->when($v['transaction_date']), 'note' => '']],
                ] + $this->purchase(['contact_id' => $t->contact_id, 'status' => $v['status'], 'discount_type' => $first || $t->discount_type == 'percentage' ? $t->discount_type : null,
                    'discount_amount' => $first || $t->discount_type == 'percentage' ? (float) $t->discount_amount : 0, 'shipping_charges' => $first ? (float) $t->shipping_charges : 0, 'additional_notes' => $t->additional_notes], $rows);
            },
            'call' => fn ($request) => app(PurchaseController::class)->store($request),
        ];
    }

    // ---------------------------------------------------------------- returns

    private function returns(): array
    {
        $combined = fn ($t) => empty($t->return_parent_id);

        return [
            'title' => __('lang_v1.purchase_return'), 'add_title' => __('lang_v1.add_purchase_return'), 'icon' => 'return', 'path' => '/purchase-return', 'create_path' => '/purchase-return/create',
            'view' => ['purchase.view', 'purchase.create'], 'create' => 'purchase.update', 'edit' => 'purchase.update', 'delete' => 'purchase.delete', 'edit_if' => $combined,
            'query' => fn () => $this->docs('purchase_return')->with('return_parent_sell'),
            'search' => ['ref_no'], 'date' => 'transaction_date',
            'filters' => fn () => [$this->select('location_id', __('purchase.business_location'), $this->locations(), ['column' => 'location_id'])],
            'row' => fn ($t) => [
                'title' => $t->ref_no, 'subtitle' => implode(' · ', array_filter([$this->contactName($t->contact), $this->parent($t)->ref_no ?? null])), 'date' => (string) $t->transaction_date,
                'amount' => (float) $t->final_total, 'status' => $this->paid($t->payment_status),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [[__('messages.date'), $t->transaction_date, 'datetime'], [__('purchase.business_location'), $t->location->name ?? null]]),
                $this->table(__('sale.products'), $this->lines($this->parent($t) ?? $t)->where('quantity_returned', '>', 0)->map(fn ($l) => [
                    'title' => $this->itemName($l), 'qty' => (float) $l->quantity_returned / $this->unitsIn($l), 'unit' => $this->unit($l),
                    'price' => (float) $l->purchase_price_inc_tax * $this->unitsIn($l), 'value' => (float) $l->quantity_returned * (float) $l->purchase_price_inc_tax,
                ])),
                self::facts(__('sale.total'), [
                    [__('purchase.net_total_amount'), $t->total_before_tax, 'money'], (float) $t->tax_amount > 0 ? [__('lang_v1.total_return_tax'), $t->tax_amount, 'money'] : null, [__('lang_v1.return_total'), $t->final_total, 'money'],
                ]),
                $this->parent($t) ? $this->table(__('lang_v1.parent_purchase'), [['title' => $this->parent($t)->ref_no, 'subtitle' => $this->api->day($this->parent($t)->transaction_date), 'route' => '/purchases/'.$t->return_parent_id]]) : [],
                $this->payments($t),
            ],
            'fields' => fn ($t) => [
                $this->field('contact', 'contact_id', __('purchase.supplier'), ['contact_type' => 'supplier', 'required' => true, 'name' => $t ? $this->contactName($t->contact) : null]),
                $this->location(['readonly' => (bool) $t] + ($t ? ['value' => $t->location_id] : [])),
                $this->text('ref_no', __('purchase.ref_no'), ['help' => __('lang_v1.leave_empty_to_autogenerate')]),
                $this->field('datetime', 'transaction_date', __('messages.date'), ['required' => true, 'default' => now()]),
                $this->field('lines', 'products', __('sale.products'), [
                    'required' => true, 'products' => true, 'stock_only' => true, 'location_field' => 'location_id', 'price_as' => 'purchase',
                    'columns' => [
                        $this->number('quantity', __('sale.qty'), ['required' => true, 'min' => 0.0001, 'default' => 1]),
                        $this->number('unit_price', __('sale.unit_price'), ['required' => true, 'as' => 'money', 'from' => 'purchase_price']),
                    ],
                    'value' => $t ? $this->lines($t)->map(fn ($l) => ['line_id' => $l->id, 'variation_id' => $l->variation_id, 'name' => $this->itemName($l), 'unit' => $l->product->unit->short_name ?? null,
                        'quantity' => (float) $l->quantity_returned, 'unit_price' => (float) $l->purchase_price_inc_tax])->all() : [],
                ]),
                $this->select('tax_id', __('purchase.purchase_tax'), $this->names(TaxRate::class)),
            ],
            'form' => function ($v, $t) {
                $old = $t ? $this->lines($t)->keyBy('id') : collect();

                return ['transaction_date' => $this->api->when($v['transaction_date']), 'final_total' => 0.0, 'tax_amount' => 0.0,
                    'products' => array_map(function ($l) use ($old) {
                        $was = $old->get($l['line_id']);

                        return ['product_id' => $l['variation']->product_id, 'variation_id' => $l['variation_id'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price']]
                            + ($was ? ['purchase_line_id' => $was->id, 'lot_number' => $was->lot_number, 'exp_date' => $this->api->day($was->exp_date)] : []);
                    }, $v['products'])] + ($t ? ['purchase_return_id' => $t->id] : []) + $v;
            },
            'store' => [CombinedPurchaseReturnController::class, 'save'],
            'update' => fn ($request) => app(CombinedPurchaseReturnController::class)->update($request),
            'destroy' => [PurchaseReturnController::class, 'destroy'],
            'actions' => fn ($t) => [$this->payAction($t, 'purchase.payments')],
        ];
    }

    /** The purchase this return is of; none for a return of several. */
    private function parent($t)
    {
        return $t->return_parent_sell;
    }
}
