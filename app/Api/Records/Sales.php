<?php

namespace App\Api\Records;

use App\Http\Controllers\SalesOrderController;
use App\Http\Controllers\SellPosController;
use App\Http\Controllers\SellReturnController;
use App\Http\Controllers\TransactionPaymentController;
use App\TaxRate;
use App\Transaction;
use App\Utils\CashRegisterUtil;
use App\Utils\ReturnUtil;
use App\Utils\Util;

/** Sales as the sale form saves them, orders, returns, shipments and subscriptions. */
class Sales extends Area
{
    public function modules(): array
    {
        return [
            'sells' => $this->sells(),
            'sales-orders' => $this->orders(),
            'sell-returns' => $this->returns(),
            'shipments' => $this->shipments(),
            'subscriptions' => $this->subscriptions(),
        ];
    }

    private function statuses(): array
    {
        return ['final' => __('sale.final'), 'draft' => __('sale.draft'), 'quotation' => __('lang_v1.quotation'), 'proforma' => __('lang_v1.proforma')];
    }

    private function statusOf($t): string
    {
        return $t->status == 'final' ? 'final' : ($t->sub_status ?: ($t->is_quotation ? 'quotation' : 'draft'));
    }

    private function sales(string $type = 'sell')
    {
        return $this->here(Transaction::where('business_id', $this->b())->where('type', $type))->with(['contact:id,name,supplier_business_name', 'location:id,name'])
            ->orderByDesc('transaction_date');
    }

    // ---------------------------------------------------------------- sales

    /** The sale form and what may be done with a sale; its own page shows it (/sales/{id}). */
    private function sells(): array
    {
        return [
            'title' => __('sale.sells'), 'add_title' => __('sale.add_sale'), 'icon' => 'order', 'create_path' => '/sells/create',
            'view' => ['sell.view', 'direct_sell.view', 'direct_sell.access', 'view_own_sell_only'],
            'create' => 'direct_sell.access', 'edit' => ['sell.update', 'direct_sell.update'], 'delete' => ['sell.delete', 'direct_sell.delete'],
            'edit_if' => fn ($t) => $this->can($t->is_direct_sale ? 'direct_sell.update' : 'sell.update') && $this->open($t) && $this->plain($t),
            'delete_if' => fn ($t) => $this->can($t->is_direct_sale ? 'direct_sell.delete' : 'sell.delete') && $this->open($t),
            'query' => fn () => $this->sales()->when(! $this->can('direct_sell.view') && $this->can('view_own_sell_only'), fn ($q) => $q->where('created_by', auth()->id())),
            'search' => ['invoice_no'], 'date' => 'transaction_date',
            'row' => fn ($t) => [
                'title' => $t->invoice_no, 'subtitle' => $this->contactName($t->contact), 'date' => (string) $t->transaction_date, 'amount' => (float) $t->final_total,
                'status' => $t->status == 'final' ? $this->paid($t->payment_status) : $this->status('draft', $this->statuses()[$this->statusOf($t)] ?? ''),
                'route' => '/sales/'.$t->id,
            ],
            'detail' => fn ($t) => [$this->facts(null, [[__('messages.date'), $t->transaction_date, 'datetime']]), $this->shipping($t)],
            'fields' => fn ($t) => [
                ...$this->saleFields($t),
                $this->select('status', __('sale.status'), $this->statuses(), ['required' => true] + ($t ? ['value' => $this->statusOf($t)] : ['default' => 'final'])),
                ...($t ? [] : $this->paidNow()),
            ],
            'form' => function ($v, $t) {
                $form = $this->saleForm($v, $t);
                if (! $t && $v['status'] == 'final' && ($v['pay_amount'] ?? 0) > 0) {
                    $form['payment'] = [['amount' => $v['pay_amount'], 'method' => $v['pay_method'], 'account_id' => $v['pay_account'] ?? null, 'note' => '', 'paid_on' => $form['transaction_date']]];
                }

                return $form;
            },
            'store' => [SellPosController::class, 'store'], 'update' => [SellPosController::class, 'update'], 'destroy' => [SellPosController::class, 'destroy'],
            'actions' => fn ($t) => [$this->finalAction($t), $this->returnAction($t), $this->shippingAction($t)],
        ];
    }

    /** No combo or modifier lines: those are edited on the portal's own screen. */
    private function plain($t): bool
    {
        return ! $t->sell_lines()->whereNotNull('parent_sell_line_id')->exists();
    }

    private function saleFields($t, bool $order = false): array
    {
        $statuses = app(Util::class)->shipping_statuses();

        return [
            $this->field('contact', 'contact_id', __('contact.customer'), ['contact_type' => 'customer', 'required' => true, 'name' => $t ? $this->contactName($t->contact) : null]),
            $this->location(['readonly' => (bool) $t] + ($t ? ['value' => $t->location_id] : [])),
            $this->field('datetime', 'transaction_date', __('messages.date'), ['required' => true, 'default' => now()]),
            $this->saleLines($t),
            $this->select('discount_type', __('sale.discount_type'), ['fixed' => __('lang_v1.fixed'), 'percentage' => __('lang_v1.percentage')], ['required' => true, 'default' => 'fixed'] + ($t && ! $t->discount_type ? ['value' => 'fixed'] : [])),
            $this->number('discount_amount', __('sale.discount_amount')),
            $this->select('tax_rate_id', __('sale.order_tax'), $this->names(TaxRate::class), $t ? ['value' => $t->tax_id] : []),
            $this->number('shipping_charges', __('sale.shipping_charges')),
            $this->note('shipping_address', __('lang_v1.shipping_address')),
            $this->select('shipping_status', __('lang_v1.shipping_status'), $statuses),
            $this->note('sale_note', __('sale.sell_note'), $t ? ['value' => $t->additional_notes] : []),
            $order ? null : $this->note('staff_note', __('sale.staff_note')),
        ];
    }

    private function saleLines($t): array
    {
        $lines = $t ? $t->sell_lines()->with(['product.unit', 'variations.product_variation', 'sub_unit'])->get() : collect();
        $taxes = $this->taxes();

        return $this->field('lines', 'products', __('sale.products'), [
            'required' => true, 'products' => true, 'location_field' => 'location_id', 'price_as' => 'sell',
            'columns' => [
                $this->number('quantity', __('sale.qty'), ['required' => true, 'min' => 0.0001, 'default' => 1]),
                $this->number('unit_price', __('sale.price_inc_tax'), ['required' => true, 'as' => 'money', 'from' => 'sell_price']),
                $this->select('line_discount_type', __('sale.discount_type'), ['fixed' => __('lang_v1.fixed'), 'percentage' => __('lang_v1.percentage')], ['required' => true, 'default' => 'fixed']),
                $this->number('line_discount_amount', __('sale.discount_amount')),
                $this->note('sell_line_note', __('lang_v1.description')),
            ],
            'value' => $lines->map(function ($l) use ($taxes) {
                $rate = 1 + ($taxes[$l->tax_id] ?? 0) / 100;
                $units = $this->unitsIn($l);

                return [
                    'line_id' => $l->id, 'variation_id' => $l->variation_id, 'name' => $this->itemName($l),
                    'unit' => $l->sub_unit->short_name ?? ($l->product->unit->short_name ?? null), 'quantity' => (float) $l->quantity / $units,
                    'unit_price' => round((float) $l->unit_price_before_discount * $rate * $units, 4),
                    'line_discount_type' => $l->line_discount_type ?: 'fixed',
                    'line_discount_amount' => round((float) $l->line_discount_amount * ($l->line_discount_type == 'percentage' ? 1 : $rate * $units), 4),
                    'sell_line_note' => $l->sell_line_note,
                ];
            })->all(),
        ]);
    }

    private function taxes()
    {
        return TaxRate::where('business_id', $this->b())->pluck('amount', 'id')->map(fn ($a) => (float) $a);
    }

    /** What is paid with a new sale. */
    private function paidNow(): array
    {
        $methods = app(\App\Utils\TransactionUtil::class)->payment_types(null, false, $this->b());
        $final = ['when' => ['status', ['final']]];

        return [
            $this->number('pay_amount', __('lang_v1.amount_paid_now'), $final),
            $this->select('pay_method', __('lang_v1.payment_method'), $methods, $final + ['required' => true, 'default' => array_key_first($methods)]),
            in_array('account', (array) session('business.enabled_modules'))
                ? $this->select('pay_account', __('lang_v1.payment_account'), $this->names(\App\Account::class, 'name', fn ($q) => $q->where('is_closed', 0)), $final) : null,
        ];
    }

    /**
     * Lines as the sale form's rows send them: the price before the discount
     * and tax, and the price the customer pays. A line that was there keeps
     * its unit, tax, lot and order line.
     *
     * @return array{0: array, 1: float} the rows and what they come to
     */
    private function saleRows(array $rows, $old): array
    {
        $taxes = $this->taxes();
        $products = [];
        $total = 0.0;
        foreach (array_values($rows) as $i => $row) {
            $v = $row['variation'];
            $line = $old->get($row['line_id']);
            $line = $line && $line->variation_id == $v->id ? $line : null;
            $units = $line ? $this->unitsIn($line) : 1.0;
            $tax_id = $line ? $line->tax_id : $v->tax_id;
            $rate = 1 + ($taxes[$tax_id] ?? 0) / 100;
            $percent = $row['line_discount_type'] == 'percentage';
            $discount = (float) ($row['line_discount_amount'] ?? 0);
            // a price nobody touched is sent as it was, not rounded
            $was = $line ? (float) $line->unit_price_before_discount * $units : null;
            $price = $was !== null && abs(round($was * $rate, 4) - $row['unit_price']) < 0.0001 ? $was : $row['unit_price'] / $rate;
            $discount = $percent ? $discount : $discount / $rate;
            $net = $percent ? $price * (1 - $discount / 100) : $price - $discount;
            $total += $net * $rate * $row['quantity'];
            $products[$i + 1] = [
                'product_type' => $v->product_type, 'product_id' => $v->product_id, 'variation_id' => $v->id, 'enable_stock' => $v->enable_stock,
                'quantity' => $row['quantity'], 'unit_price' => $price, 'line_discount_type' => $row['line_discount_type'], 'line_discount_amount' => $discount,
                'item_tax' => $net * ($rate - 1), 'tax_id' => $tax_id, 'unit_price_inc_tax' => $net * $rate,
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $line->sub_unit_id ?? $v->unit_id, 'base_unit_multiplier' => $units,
                'sell_line_note' => (string) ($row['sell_line_note'] ?? ''), 'so_line_id' => $row['so_line_id'] ?? ($line->so_line_id ?? null),
            ] + ($line ? [
                'transaction_sell_lines_id' => $line->id, 'lot_no_line_id' => $line->lot_no_line_id, 'res_service_staff_id' => $line->res_service_staff_id,
                'secondary_unit_quantity' => (float) $line->secondary_unit_quantity, 'warranty_id' => $line->warranties()->value('warranties.id'),
            ] : []);
        }

        return [$products, $total];
    }

    /** The sale form's fields. On an edit, whatever the app does not show stays as it is. */
    private function saleForm(array $v, $t = null): array
    {
        if ($t && ! $t->is_direct_sale && app(CashRegisterUtil::class)->countOpenedRegister() == 0) {
            throw new \InvalidArgumentException(__('lang_v1.open_register_first'));
        }
        [$products, $lines] = $this->saleRows($v['products'], $t ? $t->sell_lines()->with('sub_unit')->get()->keyBy('id') : collect());
        $sum = function ($lines, $type, $discount, $tax, $shipping) {
            $net = $lines - ($type == 'percentage' ? $lines * $discount / 100 : $discount);

            return [$net + $net * $tax / 100 + $shipping, $net * $tax / 100];
        };
        $discount = (float) ($v['discount_amount'] ?? 0);
        $shipping = (float) ($v['shipping_charges'] ?? 0);
        $rate = ($this->taxes()[$v['tax_rate_id'] ?? 0] ?? 0);
        [$total, $tax] = $sum($lines, $v['discount_type'], $discount, $rate, $shipping);
        // packing, rounding, redeemed points and the like
        $extra = 0.0;
        if ($t) {
            [$plain] = $sum((float) $t->total_before_tax, $t->discount_type, (float) $t->discount_amount, 0, (float) $t->shipping_charges);
            $extra = (float) $t->final_total - $plain - (float) $t->tax_amount;
            $extra = abs($extra) < 0.01 ? 0.0 : $extra;
        }

        $form = [
            'location_id' => $v['location_id'], 'contact_id' => $v['contact_id'], 'transaction_date' => $this->api->when($v['transaction_date']),
            'status' => $v['status'] ?? null, 'is_quotation' => ($v['status'] ?? '') == 'quotation' ? 1 : 0, 'products' => $products,
            'sell_price_tax' => session('business.sell_price_tax'), 'discount_type' => $v['discount_type'], 'discount_amount' => $discount,
            'tax_rate_id' => $v['tax_rate_id'] ?? '', 'tax_calculation_amount' => $tax, 'shipping_charges' => $shipping,
            'shipping_address' => $v['shipping_address'] ?? '', 'shipping_status' => $v['shipping_status'] ?? null,
            'sale_note' => $v['sale_note'] ?? '', 'final_total' => max($total + $extra, 0), 'change_return' => 0, 'advance_balance' => 0,
        ];
        if (! $t) {
            return $form + ['is_direct_sale' => 1, 'staff_note' => $v['staff_note'] ?? '', 'price_group' => 0, 'rp_redeemed' => 0, 'rp_redeemed_amount' => 0, 'payment' => []];
        }
        // payments are left alone by an edit from the app
        $form += ['is_credit_sale' => 1, 'staff_note' => $v['staff_note'] ?? $t->staff_note, 'price_group' => $t->selling_price_group_id, 'packing_charge' => (float) $t->packing_charge,
            'exchange_rate' => (float) $t->exchange_rate ?: 1.0, 'is_recurring' => $t->is_recurring];
        foreach (['invoice_no', 'commission_agent', 'source', 'custom_field_1', 'custom_field_2', 'custom_field_3', 'custom_field_4', 'shipping_details', 'delivered_to', 'delivery_person',
            'shipping_custom_field_1', 'shipping_custom_field_2', 'shipping_custom_field_3', 'shipping_custom_field_4', 'shipping_custom_field_5', 'pay_term_number', 'pay_term_type',
            'recur_interval', 'recur_interval_type', 'subscription_repeat_on', 'recur_repetitions', 'order_addresses', 'rp_redeemed', 'rp_redeemed_amount', 'types_of_service_id',
            'packing_charge_type', 'service_custom_field_1', 'service_custom_field_2', 'service_custom_field_3', 'service_custom_field_4', 'service_custom_field_5', 'service_custom_field_6',
            'round_off_amount', 'res_table_id', 'res_waiter_id', 'sales_order_ids', 'prefer_payment_method', 'prefer_payment_account', 'is_export', 'export_custom_fields_info', 'is_suspend'] as $key) {
            $form[$key] = $t->{$key};
        }
        if ($this->statusOf($t) != ($v['status'] ?? $this->statusOf($t)) && ($t->status == 'final') != ($v['status'] == 'final')) {
            unset($form['invoice_no']); // a draft that becomes an invoice gets an invoice's number
        }
        foreach (range(1, 4) as $i) {
            $form['additional_expense_key_'.$i] = $t->{'additional_expense_key_'.$i};
            $form['additional_expense_value_'.$i] = (float) $t->{'additional_expense_value_'.$i};
        }

        return $form;
    }

    private function finalAction($t): ?array
    {
        return $t->status != 'draft' || $t->type != 'sell' || ! $this->can('sell.create', 'direct_sell.access') ? null : [
            'key' => 'finalize', 'label' => __('lang_v1.convert_to_invoice'), 'icon' => 'done', 'style' => 'primary', 'confirm' => __('lang_v1.convert_to_invoice').' '.$t->invoice_no.'?',
            'call' => function () use ($t) {
                if (! $t->is_direct_sale && app(CashRegisterUtil::class)->countOpenedRegister() == 0) {
                    throw new \InvalidArgumentException(__('lang_v1.open_register_first'));
                }

                return app(SellPosController::class)->convertToInvoice($t->id);
            },
        ];
    }

    /** What has been returned of a sale, line by line: the total so far, as on the portal's return form. */
    private function returnAction($t): ?array
    {
        if ($t->type != 'sell' || $t->status != 'final' || ! $this->can('access_sell_return', 'access_own_sell_return')) {
            return null;
        }
        $lines = $t->sell_lines()->whereNull('parent_sell_line_id')->with(['product.unit', 'variations.product_variation', 'sub_unit'])->get();
        $return = Transaction::where('business_id', $this->b())->where('type', 'sell_return')->where('return_parent_id', $t->id)->first();

        return [
            'key' => 'return', 'label' => __('lang_v1.sell_return'), 'icon' => 'return',
            'fields' => [
                $this->field('datetime', 'transaction_date', __('messages.date'), ['required' => true, 'value' => $return->transaction_date ?? now()]),
                $this->field('lines', 'products', __('lang_v1.return_quantity'), [
                    'required' => true, 'products' => true, 'fixed' => true, 'price_as' => 'sell',
                    'columns' => [$this->number('quantity', __('lang_v1.return_quantity'), ['value' => 0])],
                    'value' => $lines->map(fn ($l) => [
                        'line_id' => $l->id, 'variation_id' => $l->variation_id, 'name' => $this->itemName($l), 'unit' => $l->sub_unit->short_name ?? ($l->product->unit->short_name ?? null),
                        'price' => (float) $l->unit_price_inc_tax * $this->unitsIn($l), 'stock' => null, 'most' => (float) $l->quantity / $this->unitsIn($l),
                        'quantity' => (float) $l->quantity_returned / $this->unitsIn($l),
                    ])->all(),
                ]),
                $this->select('discount_type', __('sale.discount_type'), ['fixed' => __('lang_v1.fixed'), 'percentage' => __('lang_v1.percentage')],
                    ['required' => true, 'value' => ($return ?? $t)->discount_type ?: 'fixed']),
                $this->number('discount_amount', __('sale.discount_amount'), ['value' => $return->discount_amount ?? ($t->discount_type == 'percentage' ? $t->discount_amount : 0)]),
            ],
            'form' => function ($v) use ($t, $lines, $return) {
                $prices = $lines->keyBy('id');
                $products = collect($v['products'])->filter(fn ($r) => $prices->has($r['line_id']))->map(fn ($r) => [
                    'sell_line_id' => $r['line_id'], 'quantity' => (float) $r['quantity'], 'unit_price_inc_tax' => (float) $prices[$r['line_id']]->unit_price_inc_tax,
                ])->values()->all();
                if (! $return && collect($products)->sum('quantity') <= 0) {
                    throw new \InvalidArgumentException(__('lang_v1.error_return_no_lines'));
                }

                return ['transaction_id' => $t->id, 'transaction_date' => $this->api->when($v['transaction_date']), 'invoice_no' => $return->invoice_no ?? null, 'products' => $products,
                    'discount_type' => $v['discount_type'], 'discount_amount' => (float) $v['discount_amount'], 'tax_id' => $t->tax_id];
            },
            'call' => fn ($request) => app(SellReturnController::class)->store($request),
        ];
    }

    // ---------------------------------------------------------------- orders

    private function orders(): array
    {
        $statuses = Transaction::sales_order_statuses(true);
        $tone = ['ordered' => 'info', 'partial' => 'warning', 'completed' => 'success'];

        return [
            'title' => __('lang_v1.sales_orders'), 'add_title' => __('lang_v1.add_sales_order'), 'icon' => 'order', 'path' => '/sales-order',
            'on' => fn () => ! empty(json_decode((string) session('business.pos_settings'), true)['enable_sales_order']),
            'view' => ['so.view_all', 'so.view_own', 'so.create'], 'create' => 'so.create', 'edit' => 'so.update', 'delete' => 'so.delete',
            'edit_if' => fn ($t) => $this->open($t) && $this->plain($t),
            'query' => fn () => $this->sales('sales_order')->when(! $this->can('so.view_all'), fn ($q) => $q->where('created_by', auth()->id())),
            'search' => ['invoice_no'], 'date' => 'transaction_date',
            'filters' => fn () => [
                $this->select('status', __('sale.status'), $statuses, ['column' => 'status']),
                $this->select('location_id', __('purchase.business_location'), $this->locations(), ['column' => 'location_id']),
                $this->select('shipping_status', __('lang_v1.shipping_status'), app(Util::class)->shipping_statuses(), ['column' => 'shipping_status']),
            ],
            'row' => fn ($t) => [
                'title' => $t->invoice_no, 'subtitle' => $this->contactName($t->contact), 'date' => (string) $t->transaction_date, 'amount' => (float) $t->final_total,
                'status' => $this->status($t->status, $statuses[$t->status] ?? '', $tone[$t->status] ?? 'muted'),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [
                    [__('messages.date'), $t->transaction_date, 'datetime'], [__('purchase.business_location'), $t->location->name ?? null],
                    [__('lang_v1.added_by'), $t->sales_person->user_full_name ?? null], [__('sale.sell_note'), $t->additional_notes],
                ]),
                $this->table(__('sale.products'), $this->orderLines($t)->map(fn ($l) => [
                    'title' => $this->itemName($l), 'qty' => (float) $l->quantity / $this->unitsIn($l), 'unit' => $l->sub_unit->short_name ?? ($l->product->unit->short_name ?? null),
                    'price' => (float) $l->unit_price_inc_tax * $this->unitsIn($l), 'value' => (float) $l->quantity * (float) $l->unit_price_inc_tax,
                    'subtitle' => $l->so_quantity_invoiced > 0 ? __('lang_v1.quantity_remaining').': '.$this->qty(($l->quantity - $l->so_quantity_invoiced) / $this->unitsIn($l)) : null,
                ])),
                $this->totals($t), $this->shipping($t),
            ],
            'fields' => fn ($t) => $this->saleFields($t, true),
            'form' => fn ($v, $t) => ['status' => $t->status ?? 'ordered', 'type' => 'sales_order'] + $this->saleForm(['status' => $t->status ?? 'ordered'] + $v, $t),
            'store' => [SellPosController::class, 'store'], 'update' => [SellPosController::class, 'update'], 'destroy' => [SellPosController::class, 'destroy'],
            'actions' => fn ($t) => [
                $this->invoiceAction($t),
                ! $this->isAdmin() || $t->status == 'completed' ? null : [
                    'key' => 'status', 'label' => __('lang_v1.edit_status'), 'icon' => 'status',
                    'fields' => [$this->select('status', __('sale.status'), $statuses, ['required' => true, 'value' => $t->status])],
                    'call' => fn ($request) => app(SalesOrderController::class)->postEditSalesOrderStatus($request, $t->id),
                ],
                $this->shippingAction($t),
            ],
        ];
    }

    private function orderLines($t)
    {
        return $t->sell_lines()->whereNull('parent_sell_line_id')->with(['product.unit', 'variations.product_variation', 'sub_unit'])->get();
    }

    protected function totals($t): array
    {
        return self::facts(__('sale.total'), [
            [__('sale.subtotal'), $t->total_before_tax, 'money'],
            (float) $t->discount_amount > 0 ? [__('sale.discount'), $t->discount_amount, $t->discount_type == 'percentage' ? 'percent' : 'money'] : null,
            (float) $t->tax_amount > 0 ? [__('sale.order_tax'), $t->tax_amount, 'money'] : null,
            (float) $t->shipping_charges > 0 ? [__('sale.shipping_charges'), $t->shipping_charges, 'money'] : null,
            [__('sale.total'), $t->final_total, 'money'],
        ]);
    }

    /** An invoice for what is left of an order. */
    private function invoiceAction($t): ?array
    {
        if ($t->status == 'completed' || ! $this->can('direct_sell.access')) {
            return null;
        }
        $lines = $this->orderLines($t)->filter(fn ($l) => $l->quantity > $l->so_quantity_invoiced);

        return $lines->isEmpty() ? null : [
            'key' => 'invoice', 'label' => __('sale.add_sale'), 'icon' => 'document', 'style' => 'primary',
            'fields' => [
                $this->field('datetime', 'transaction_date', __('messages.date'), ['required' => true, 'value' => now()]),
                $this->field('lines', 'products', __('sale.products'), [
                    'required' => true, 'products' => true, 'fixed' => true, 'price_as' => 'sell',
                    'columns' => [$this->number('quantity', __('sale.qty'), ['value' => 0])],
                    'value' => $lines->map(fn ($l) => [
                        'line_id' => $l->id, 'variation_id' => $l->variation_id, 'name' => $this->itemName($l), 'unit' => $l->sub_unit->short_name ?? ($l->product->unit->short_name ?? null),
                        'price' => (float) $l->unit_price_inc_tax * $this->unitsIn($l), 'most' => (float) ($l->quantity - $l->so_quantity_invoiced) / $this->unitsIn($l),
                        'quantity' => (float) ($l->quantity - $l->so_quantity_invoiced) / $this->unitsIn($l),
                    ])->values()->all(),
                ]),
                ...array_map(fn ($f) => $f ? array_diff_key($f, ['when' => 1]) : null, $this->paidNow()),
            ],
            'form' => function ($v) use ($t, $lines) {
                $old = $lines->keyBy('id');
                $taxes = $this->taxes();
                $rows = [];
                foreach ($v['products'] as $r) {
                    $l = $old->get($r['line_id']);
                    if (! $l || (float) $r['quantity'] <= 0) {
                        continue;
                    }
                    $units = $this->unitsIn($l);
                    if ($r['quantity'] * $units > $l->quantity - $l->so_quantity_invoiced + 0.0001) {
                        throw new \InvalidArgumentException($this->itemName($l).': '.__('lang_v1.quantity_remaining').' '.$this->qty(($l->quantity - $l->so_quantity_invoiced) / $units));
                    }
                    $rate = 1 + ($taxes[$l->tax_id] ?? 0) / 100;
                    $rows[] = $r + ['unit_price' => round((float) $l->unit_price_before_discount * $rate * $units, 4), 'line_discount_type' => $l->line_discount_type ?: 'fixed',
                        'line_discount_amount' => (float) $l->line_discount_amount * ($l->line_discount_type == 'percentage' ? 1 : $rate * $units), 'so_line_id' => $l->id, 'sell_line_note' => $l->sell_line_note];
                }
                if (empty($rows)) {
                    throw new \InvalidArgumentException(__('lang_v1.error_return_no_lines'));
                }
                $percent = $t->discount_type == 'percentage';
                $form = $this->saleForm(['products' => $rows, 'location_id' => $t->location_id, 'contact_id' => $t->contact_id, 'transaction_date' => $v['transaction_date'], 'status' => 'final',
                    'discount_type' => $t->discount_type ?: 'fixed', 'discount_amount' => $percent || $t->status == 'ordered' ? (float) $t->discount_amount : 0.0, 'tax_rate_id' => $t->tax_id,
                    'shipping_charges' => $t->status == 'ordered' ? (float) $t->shipping_charges : 0.0, 'shipping_address' => $t->shipping_address, 'shipping_status' => $t->shipping_status, 'sale_note' => $t->additional_notes]);
                foreach ($form['products'] as $i => $p) {
                    $l = $old->get($p['so_line_id']);
                    $form['products'][$i] = ['sub_unit_id' => $l->sub_unit_id ?? $p['sub_unit_id'], 'base_unit_multiplier' => $this->unitsIn($l)] + $p;
                }
                $form['sales_order_ids'] = [$t->id];
                if (($v['pay_amount'] ?? 0) > 0) {
                    $form['payment'] = [['amount' => $v['pay_amount'], 'method' => $v['pay_method'], 'account_id' => $v['pay_account'] ?? null, 'note' => '']];
                }

                return $form;
            },
            'call' => fn ($request) => app(SellPosController::class)->store($request),
        ];
    }

    // ---------------------------------------------------------------- returns

    private function returns(): array
    {
        return [
            'title' => __('lang_v1.sell_return'), 'icon' => 'return', 'path' => '/sell-return',
            'view' => ['access_sell_return', 'access_own_sell_return'], 'delete' => ['access_sell_return', 'access_own_sell_return'],
            'query' => fn () => $this->sales('sell_return')->where('status', 'final')->with('return_parent_sell:id,invoice_no,transaction_date')
                ->when(! $this->can('access_sell_return'), fn ($q) => $q->where('created_by', auth()->id())),
            'search' => ['invoice_no'], 'date' => 'transaction_date',
            'filters' => fn () => [$this->select('location_id', __('purchase.business_location'), $this->locations(), ['column' => 'location_id'])],
            'row' => fn ($t) => [
                'title' => $t->invoice_no, 'subtitle' => implode(' · ', array_filter([$this->contactName($t->contact), $t->return_parent_sell->invoice_no ?? null])),
                'date' => (string) $t->transaction_date, 'amount' => (float) $t->final_total, 'status' => $this->paid($t->payment_status),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [[__('messages.date'), $t->transaction_date, 'datetime'], [__('purchase.business_location'), $t->location->name ?? null]]),
                $this->table(__('sale.products'), $t->return_parent_sell ? $t->return_parent_sell->sell_lines()->where('quantity_returned', '>', 0)
                    ->with(['product.unit', 'variations.product_variation', 'sub_unit'])->get()->map(fn ($l) => [
                        'title' => $this->itemName($l), 'qty' => (float) $l->quantity_returned / $this->unitsIn($l), 'unit' => $l->sub_unit->short_name ?? ($l->product->unit->short_name ?? null),
                        'price' => (float) $l->unit_price_inc_tax * $this->unitsIn($l), 'value' => (float) $l->quantity_returned * (float) $l->unit_price_inc_tax,
                    ]) : []),
                $this->totals($t),
                $t->return_parent_sell ? $this->table(__('lang_v1.parent_sale'), [['title' => $t->return_parent_sell->invoice_no, 'subtitle' => $this->api->day($t->return_parent_sell->transaction_date), 'route' => '/sales/'.$t->return_parent_id]]) : [],
                $this->payments($t),
            ],
            'destroy' => [SellReturnController::class, 'destroy'],
            'actions' => fn ($t) => [$this->payAction($t, 'sell.payments')],
        ];
    }

    // ---------------------------------------------------------------- shipments

    private function shipments(): array
    {
        return [
            'title' => __('lang_v1.shipments'), 'icon' => 'shipping', 'path' => '/shipments',
            'view' => ['access_shipping', 'access_own_shipping', 'access_commission_agent_shipping'],
            'query' => fn () => $this->sales()->where('status', 'final')->whereNotNull('shipping_status')->with('delivery_person_user')
                ->when(! $this->isAdmin() && ! $this->can('access_shipping'), fn ($q) => $q->where(fn ($w) => $w->whereRaw('1 = 0')
                    ->when($this->can('access_own_shipping'), fn ($x) => $x->orWhere('created_by', auth()->id()))
                    ->when($this->can('access_commission_agent_shipping'), fn ($x) => $x->orWhere('commission_agent', auth()->id()))))
                ->when(! $this->isAdmin() && $this->can('access_pending_shipments_only'), fn ($q) => $q->where('shipping_status', '!=', 'delivered')),
            'search' => ['invoice_no', 'shipping_address', 'delivered_to'], 'date' => 'transaction_date',
            'filters' => fn () => [
                $this->select('shipping_status', __('lang_v1.shipping_status'), app(Util::class)->shipping_statuses(), ['column' => 'shipping_status']),
                $this->select('delivery_person', __('lang_v1.delivery_person'), $this->users(), ['column' => 'delivery_person']),
            ],
            'row' => fn ($t) => [
                'title' => $t->invoice_no, 'subtitle' => implode("\n", array_filter([$this->contactName($t->contact), $t->shipping_address])), 'date' => (string) $t->transaction_date,
                'status' => $this->shippingStatus($t->shipping_status),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [[__('messages.date'), $t->transaction_date, 'datetime'], [__('contact.mobile'), $t->contact->mobile ?? null], [__('sale.total'), $t->final_total, 'money'],
                    [__('sale.payment_status'), $this->paid($t->payment_status)['label'] ?? null]]),
                $this->shipping($t),
                $this->table(__('sale.products'), $this->orderLines($t)->map(fn ($l) => ['title' => $this->itemName($l), 'qty' => (float) $l->quantity / $this->unitsIn($l), 'unit' => $l->sub_unit->short_name ?? ($l->product->unit->short_name ?? null)])),
                $this->table(__('lang_v1.activities'), \Spatie\Activitylog\Models\Activity::forSubject($t)->with('causer')->where('description', 'shipping_edited')->latest()->get()->map(fn ($a) => [
                    'title' => $this->shippingStatus($a->getExtraProperty('attributes')['shipping_status'] ?? null)['label'] ?? __('lang_v1.edit_shipping'),
                    'subtitle' => implode(' · ', array_filter([$a->causer->user_full_name ?? null, $a->getExtraProperty('update_note')])), 'value' => (string) $a->created_at, 'type' => 'datetime'])),
            ],
            'actions' => fn ($t) => [array_merge($this->shippingAction($t) ?? [], ['style' => 'primary']), $this->can('direct_sell.view', 'sell.view') ? ['key' => 'sale', 'label' => __('lang_v1.parent_sale'), 'icon' => 'open', 'route' => '/sales/'.$t->id] : null],
        ];
    }

    // ---------------------------------------------------------------- subscriptions

    private function subscriptions(): array
    {
        $every = function ($t) {
            $text = $t->recur_interval.' '.__('lang_v1.'.$t->recur_interval_type);

            return $t->recur_interval_type == 'months' && $t->subscription_repeat_on ? $text.' ('.__('lang_v1.repeat_on').': '.$t->subscription_repeat_on.')' : $text;
        };

        return [
            'title' => __('lang_v1.subscriptions'), 'icon' => 'subscription', 'path' => '/sells/subscriptions', 'needs' => 'subscription',
            'view' => ['sell.view', 'direct_sell.access'],
            'query' => fn () => $this->sales()->where('status', 'final')->where('is_recurring', 1),
            'search' => ['invoice_no', 'subscription_no'], 'date' => 'transaction_date',
            'row' => fn ($t) => [
                'title' => $t->subscription_no ?: $t->invoice_no, 'subtitle' => implode(' · ', array_filter([$this->contactName($t->contact), $every($t)])),
                'date' => (string) $t->transaction_date, 'amount' => (float) $t->final_total,
                'status' => $t->recur_stopped_on ? $this->status('stopped', __('lang_v1.subscription_stopped'), 'danger') : $this->status('active', __('business.is_active'), 'success'),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [
                    [__('sale.invoice_no'), $t->invoice_no], [__('purchase.business_location'), $t->location->name ?? null], [__('lang_v1.subscription_interval'), $every($t)],
                    [__('lang_v1.no_of_repetitions'), $t->recur_repetitions ?: null], [__('lang_v1.upcoming_invoice'), $this->nextInvoice($t), 'date'],
                ]),
                $this->table(__('lang_v1.generated_invoices'), $t->subscription_invoices->map(fn ($i) => ['title' => $i->invoice_no, 'subtitle' => $this->api->day($i->transaction_date), 'value' => (float) $i->final_total, 'route' => '/sales/'.$i->id])),
            ],
            'actions' => fn ($t) => [
                ! $this->can('sell.create') ? null : [
                    'key' => 'toggle', 'label' => $t->recur_stopped_on ? __('lang_v1.start_subscription') : __('lang_v1.stop_subscription'), 'icon' => $t->recur_stopped_on ? 'play' : 'reject',
                    'style' => $t->recur_stopped_on ? 'primary' : 'danger', 'confirm' => ($t->recur_stopped_on ? __('lang_v1.start_subscription') : __('lang_v1.stop_subscription')).'?',
                    'call' => fn () => app(SellPosController::class)->toggleRecurringInvoices($t->id),
                ],
                ['key' => 'sale', 'label' => __('lang_v1.parent_sale'), 'icon' => 'open', 'route' => '/sales/'.$t->id],
            ],
        ];
    }

    private function nextInvoice($t): ?string
    {
        if ($t->recur_stopped_on) {
            return null;
        }
        $last = \Carbon::parse($t->subscription_invoices->max('transaction_date') ?? $t->transaction_date)->startOfDay();
        if ($t->recur_interval_type == 'months' && $t->subscription_repeat_on) {
            $last->startOfMonth()->addDays(min($t->subscription_repeat_on, $last->daysInMonth) - 1);
        }

        $next = match ($t->recur_interval_type) {
            'days' => $last->addDays((int) $t->recur_interval), 'months' => $last->addMonthsNoOverflow((int) $t->recur_interval), 'years' => $last->addYears((int) $t->recur_interval), default => null,
        };

        return $next?->format('Y-m-d');
    }
}
