<?php

namespace App\Api\Records;

use App\ExpenseCategory;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\StockAdjustmentController;
use App\Http\Controllers\StockTransferController;
use App\TaxRate;
use App\Transaction;
use App\Utils\TransactionUtil;

/** Stock moving between locations or taken out, and expenses. */
class Stock extends Area
{
    public function modules(): array
    {
        return [
            'stock-transfers' => $this->transfers(),
            'stock-adjustments' => $this->adjustments(),
            'expenses' => $this->expenses(),
        ];
    }

    private function editable($t): bool
    {
        return (bool) app(TransactionUtil::class)->canBeEdited($t, session('business.transaction_edit_days'));
    }

    // ---------------------------------------------------------------- transfers

    private function transferStatus(?string $status): array
    {
        $status = in_array($status, ['final', 'completed', 'received']) ? 'completed' : (string) $status;

        return $this->status($status, $status == 'completed' ? __('restaurant.completed') : __('lang_v1.'.$status), ['completed' => 'success', 'pending' => 'warning', 'in_transit' => 'info'][$status] ?? 'muted');
    }

    private function transfers(): array
    {
        $statuses = ['pending' => __('lang_v1.pending'), 'in_transit' => __('lang_v1.in_transit'), 'completed' => __('restaurant.completed')];

        return [
            'title' => __('lang_v1.stock_transfers'), 'add_title' => __('lang_v1.add_stock_transfer'), 'icon' => 'transfer', 'needs' => 'stock_transfers',
            'path' => '/stock-transfers', 'create_path' => '/stock-transfers/create',
            'view' => ['purchase.view', 'purchase.create'], 'create' => 'purchase.create', 'edit' => 'purchase.create', 'delete' => 'purchase.delete',
            'edit_if' => fn ($t) => $t->status != 'final', 'delete_if' => fn ($t) => $this->editable($t),
            'query' => function () {
                $query = Transaction::where('transactions.business_id', $this->b())->where('transactions.type', 'sell_transfer')
                    ->join('transactions as t2', 't2.transfer_parent_id', '=', 'transactions.id')
                    ->leftJoin('business_locations as l1', 'l1.id', '=', 'transactions.location_id')
                    ->leftJoin('business_locations as l2', 'l2.id', '=', 't2.location_id')
                    ->select('transactions.*', 't2.location_id as to_location_id', 'l1.name as from_name', 'l2.name as to_name')
                    ->orderByDesc('transactions.transaction_date');
                $permitted = auth()->user()->permitted_locations();

                return $permitted == 'all' ? $query
                    : $query->where(fn ($w) => $w->whereIn('transactions.location_id', $permitted)->orWhereIn('t2.location_id', $permitted));
            },
            'search' => ['transactions.ref_no', 'transactions.additional_notes'], 'date' => 'transactions.transaction_date',
            'filters' => fn () => [$this->select('status', __('sale.status'), $statuses,
                ['apply' => fn ($q, $v) => $q->where('transactions.status', $v == 'completed' ? 'final' : $v)])],
            'row' => fn ($t) => [
                'title' => $t->ref_no, 'subtitle' => $t->from_name.$this->arrow().$t->to_name, 'date' => (string) $t->transaction_date,
                'amount' => (float) $t->final_total, 'status' => $this->transferStatus($t->status),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [
                    [__('messages.date'), $t->transaction_date, 'datetime'],
                    [__('lang_v1.location_from'), $t->from_name], [__('lang_v1.location_to'), $t->to_name],
                    [__('lang_v1.added_by'), $t->sales_person->user_full_name ?? null],
                    [__('purchase.additional_notes'), $t->additional_notes],
                ]),
                $this->items($t->sell_lines()->with(['product.unit', 'variations.product_variation', 'sub_unit'])->get(), 'unit_price'),
                self::facts(__('sale.total'), [
                    [__('purchase.net_total_amount'), $t->total_before_tax - $t->shipping_charges, 'money'],
                    [__('lang_v1.shipping_charges'), $t->shipping_charges, 'money'], [__('purchase.purchase_total'), $t->final_total, 'money'],
                ]),
            ],
            'fields' => fn ($t) => [
                $this->location(['readonly' => (bool) $t] + ($t ? ['value' => $t->location_id] : []), 'location_id')
                    + [] ,
                $this->select('transfer_location_id', __('lang_v1.location_to'), $this->locations() + ($t ? [$t->to_location_id => $t->to_name] : []),
                    ['required' => true, 'readonly' => (bool) $t] + ($t ? ['value' => $t->to_location_id] : [])),
                $this->field('datetime', 'transaction_date', __('messages.date'), ['required' => true, 'default' => now()]),
                $this->select('status', __('sale.status'), $statuses, ['required' => true, 'default' => 'completed', 'help' => __('lang_v1.completed_status_help')]),
                $this->stockLines($t ? $t->sell_lines()->with(['product.unit', 'variations.product_variation', 'sub_unit'])->get() : []),
                $this->number('shipping_charges', __('lang_v1.shipping_charges')),
                $this->note('additional_notes', __('purchase.additional_notes')),
            ],
            'form' => function ($v, $t) {
                [$products, $total] = $this->products($v['products'], $t ? $t->sell_lines()->with('sub_unit')->get() : collect());
                $shipping = (float) ($v['shipping_charges'] ?? 0);

                return ['transaction_date' => $this->api->when($v['transaction_date']), 'ref_no' => $t->ref_no ?? '', 'shipping_charges' => $shipping,
                    'final_total' => $total + $shipping, 'products' => $products, 'additional_notes' => $v['additional_notes'] ?? ''] + $v;
            },
            'store' => [StockTransferController::class, 'store'], 'update' => [StockTransferController::class, 'update'],
            'destroy' => [StockTransferController::class, 'destroy'],
            'actions' => fn ($t) => $t->status == 'final' || ! $this->can('purchase.update') ? [] : [[
                'key' => 'status', 'label' => __('lang_v1.update_status'), 'icon' => 'status', 'style' => 'primary',
                'fields' => [$this->select('status', __('sale.status'), $statuses, ['required' => true, 'value' => $t->status, 'help' => __('lang_v1.completed_status_help')])],
                'call' => fn ($request) => app(StockTransferController::class)->updateStatus($request, $t->id),
            ]],
        ];
    }

    /** The items field of a transfer or an adjustment. */
    private function stockLines($lines): array
    {
        return $this->field('lines', 'products', __('sale.products'), [
            'required' => true, 'products' => true, 'stock_only' => true, 'location_field' => 'location_id', 'price_as' => 'purchase',
            'columns' => [$this->number('quantity', __('sale.qty'), ['required' => true, 'min' => 0.0001, 'default' => 1])],
            'value' => collect($lines)->map(fn ($l) => [
                'line_id' => $l->id, 'variation_id' => $l->variation_id, 'name' => $this->itemName($l),
                'unit' => $l->sub_unit->short_name ?? ($l->product->unit->short_name ?? null),
                'price' => (float) $l->unit_price * $this->unitsIn($l), 'quantity' => (float) $l->quantity / $this->unitsIn($l),
            ])->all(),
        ]);
    }

    /** Those items as the portal's form posts them; a line that was there keeps its unit, price and lot. */
    private function products(array $rows, $old): array
    {
        $old = $old->keyBy('id');
        $total = 0;
        $products = [];
        foreach ($rows as $row) {
            $v = $row['variation'];
            if (! $v->enable_stock) {
                throw new \InvalidArgumentException(__('lang_v1.stock_not_tracked', ['name' => $v->product_name]));
            }
            $line = $old->get($row['line_id']);
            $line = $line && $line->variation_id == $v->id ? $line : null;
            $units = $line ? $this->unitsIn($line) : 1.0;
            $price = $line ? (float) $line->unit_price * $units : (float) $v->default_purchase_price;
            $total += $row['quantity'] * $price;
            $products[] = [
                'product_id' => $v->product_id, 'variation_id' => $v->id, 'enable_stock' => 1, 'quantity' => $row['quantity'], 'unit_price' => $price,
                'price' => $row['quantity'] * $price, 'base_unit_multiplier' => $units, 'product_unit_id' => $v->unit_id,
                'sub_unit_id' => $line->sub_unit_id ?? $v->unit_id,
            ] + ($line ? ['transaction_sell_lines_id' => $line->id, 'lot_no_line_id' => $line->lot_no_line_id] : []);
        }

        return [$products, $total];
    }

    // ---------------------------------------------------------------- adjustments

    private function adjustments(): array
    {
        $types = ['normal' => __('stock_adjustment.normal'), 'abnormal' => __('stock_adjustment.abnormal')];

        return [
            'title' => __('stock_adjustment.stock_adjustments'), 'add_title' => __('stock_adjustment.add'), 'icon' => 'adjustment', 'needs' => 'stock_adjustment',
            'path' => '/stock-adjustments', 'create_path' => '/stock-adjustments/create',
            'view' => ['purchase.view', 'purchase.create'], 'create' => 'purchase.create', 'delete' => 'purchase.delete',
            'query' => fn () => $this->here(Transaction::where('business_id', $this->b())->where('type', 'stock_adjustment')->with('location:id,name'))->orderByDesc('transaction_date'),
            'search' => ['ref_no', 'additional_notes'], 'date' => 'transaction_date',
            'filters' => fn () => [
                $this->select('location_id', __('purchase.business_location'), $this->locations(), ['column' => 'location_id']),
                $this->select('adjustment_type', __('stock_adjustment.adjustment_type'), $types, ['column' => 'adjustment_type']),
            ],
            'row' => fn ($t) => [
                'title' => $t->ref_no, 'subtitle' => implode(' · ', array_filter([$t->location->name ?? null, $t->additional_notes])), 'date' => (string) $t->transaction_date,
                'amount' => (float) $t->final_total,
                'status' => $this->status($t->adjustment_type, $types[$t->adjustment_type] ?? '', $t->adjustment_type == 'abnormal' ? 'warning' : 'muted'),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [
                    [__('messages.date'), $t->transaction_date, 'datetime'], [__('purchase.business_location'), $t->location->name ?? null],
                    [__('lang_v1.added_by'), $t->sales_person->user_full_name ?? null],
                    [__('stock_adjustment.reason_for_stock_adjustment'), $t->additional_notes],
                ]),
                $this->items($t->stock_adjustment_lines()->with(['variation.product.unit', 'variation.product_variation'])->get(), 'unit_price'),
                self::facts(__('sale.total'), [
                    [__('stock_adjustment.total_amount'), $t->final_total, 'money'],
                    [__('stock_adjustment.total_amount_recovered'), $t->total_amount_recovered, 'money'],
                ]),
            ],
            'fields' => fn () => [
                $this->location(),
                $this->field('datetime', 'transaction_date', __('messages.date'), ['required' => true, 'default' => now()]),
                $this->select('adjustment_type', __('stock_adjustment.adjustment_type'), $types, ['required' => true, 'default' => 'normal', 'help' => __('tooltip.adjustment_type')]),
                $this->stockLines([]),
                $this->number('total_amount_recovered', __('stock_adjustment.total_amount_recovered'), ['help' => __('tooltip.total_amount_recovered')]),
                $this->note('additional_notes', __('stock_adjustment.reason_for_stock_adjustment')),
            ],
            'form' => function ($v) {
                [$products, $total] = $this->products($v['products'], collect());

                return ['transaction_date' => $this->api->when($v['transaction_date']), 'ref_no' => '', 'final_total' => $total, 'products' => $products,
                    'total_amount_recovered' => (float) ($v['total_amount_recovered'] ?? 0), 'additional_notes' => $v['additional_notes'] ?? ''] + $v;
            },
            'store' => [StockAdjustmentController::class, 'store'], 'destroy' => [StockAdjustmentController::class, 'destroy'],
        ];
    }

    // ---------------------------------------------------------------- expenses

    private function expenses(): array
    {
        $intervals = ['days' => __('lang_v1.days'), 'months' => __('lang_v1.months'), 'years' => __('lang_v1.years')];
        $payment = ['due' => __('lang_v1.due'), 'partial' => __('lang_v1.partial'), 'paid' => __('lang_v1.paid')];
        $categories = fn () => $this->names(ExpenseCategory::class, 'name', fn ($q) => $q->whereNull('parent_id'));

        return [
            'title' => __('expense.expenses'), 'add_title' => __('expense.add_expense'), 'icon' => 'expense', 'needs' => 'expenses',
            'path' => '/expenses', 'create_path' => '/expenses/create',
            'view' => ['all_expense.access', 'view_own_expense'], 'create' => 'expense.add', 'edit' => 'expense.edit', 'delete' => 'expense.delete',
            'query' => function () {
                $query = $this->here(Transaction::where('business_id', $this->b())->whereIn('type', ['expense', 'expense_refund'])
                    ->with(['location:id,name', 'contact:id,name,supplier_business_name', 'payment_lines', 'transaction_for'])->orderByDesc('transaction_date'));

                return $this->can('all_expense.access') ? $query
                    : $query->where(fn ($w) => $w->where('created_by', auth()->id())->orWhere('expense_for', auth()->id()));
            },
            'search' => ['ref_no', 'additional_notes'], 'date' => 'transaction_date',
            'filters' => fn () => [
                $this->select('expense_category_id', __('expense.expense_category'), $categories(), ['column' => 'expense_category_id']),
                $this->select('payment_status', __('purchase.payment_status'), $payment, ['column' => 'payment_status']),
                $this->select('location_id', __('purchase.business_location'), $this->locations(), ['column' => 'location_id']),
            ],
            'row' => fn ($t) => [
                'title' => $this->category($t->expense_category_id) ?: __('expense.expenses'),
                'subtitle' => implode(' · ', array_filter([$t->ref_no, $t->additional_notes])), 'date' => (string) $t->transaction_date,
                'amount' => (float) $t->final_total * ($t->type == 'expense_refund' ? -1 : 1), 'status' => $this->paid($t->payment_status),
            ],
            'detail' => fn ($t) => [
                self::facts(null, [
                    [__('purchase.ref_no'), $t->ref_no], [__('messages.date'), $t->transaction_date, 'datetime'],
                    [__('purchase.business_location'), $t->location->name ?? null], [__('product.sub_category'), $this->category($t->expense_sub_category_id)],
                    [__('expense.expense_for'), $t->transaction_for->user_full_name ?? null], [__('lang_v1.expense_for_contact'), $this->contactName($t->contact)],
                    [__('product.tax'), $t->tax->name ?? null], [__('lang_v1.is_refund'), $t->type == 'expense_refund' ?: null, 'switch'],
                    [__('lang_v1.is_recurring'), $t->is_recurring ? trim($t->recur_interval.' '.($intervals[$t->recur_interval_type] ?? '')) : null],
                    [__('expense.expense_note'), $t->additional_notes],
                ]),
                self::facts(__('sale.total'), [
                    [__('sale.total_amount'), $t->final_total, 'money'], [__('lang_v1.paid'), $t->payment_lines->sum('amount'), 'money'],
                    [__('purchase.payment_due'), max($t->final_total - $t->payment_lines->sum('amount'), 0), 'money'],
                ]),
                $this->payments($t),
            ],
            'fields' => fn ($t) => [
                $this->location(),
                $this->select('expense_category_id', __('expense.expense_category'), $categories()),
                $this->select('expense_sub_category_id', __('product.sub_category'), $this->names(ExpenseCategory::class, 'name', fn ($q) => $q->whereNotNull('parent_id')), ['optional_group' => true]),
                $this->number('final_total', __('sale.total_amount'), ['required' => true, 'min' => 0.0001, 'big' => true]),
                $this->field('datetime', 'transaction_date', __('messages.date'), ['required' => true, 'default' => now()]),
                $this->text('ref_no', __('purchase.ref_no'), ['help' => __('lang_v1.leave_empty_to_autogenerate')]),
                $this->select('expense_for', __('expense.expense_for'), $this->users(), ['help' => __('tooltip.expense_for')]),
                $this->field('contact', 'contact_id', __('lang_v1.expense_for_contact'), ['contact_type' => null, 'name' => $t ? $this->contactName($t->contact) : null]),
                $this->select('tax_id', __('product.applicable_tax'), $this->names(TaxRate::class)),
                $t ? null : $this->yesNo('is_refund', __('lang_v1.is_refund'), ['help' => __('lang_v1.is_refund_help')]),
                $this->note('additional_notes', __('expense.expense_note')),
                $this->yesNo('is_recurring', __('lang_v1.is_recurring'), ['help' => __('lang_v1.recurring_expense_help')]),
                $this->number('recur_interval', __('lang_v1.recur_interval'), ['default' => 1, 'min' => 1, 'when' => ['is_recurring', [1]]]),
                $this->select('recur_interval_type', '', $intervals, ['default' => 'months', 'when' => ['is_recurring', [1]]]),
                $this->number('recur_repetitions', __('lang_v1.no_of_repetitions'), ['help' => __('lang_v1.recur_expense_repetition_help'), 'when' => ['is_recurring', [1]]]),
                $this->select('subscription_repeat_on', __('lang_v1.repeat_on'), array_combine(range(1, 30), range(1, 30)), ['when' => ['is_recurring', [1]]]),
                ...($t ? [] : $this->expensePayment()),
            ],
            'form' => function ($v, $t) {
                $form = ['transaction_date' => $this->api->when($v['transaction_date'])] + $v;
                foreach (['recur_interval', 'recur_repetitions'] as $k) {
                    $form[$k] = isset($v[$k]) ? (int) $v[$k] : null;
                }
                if (! $t) {
                    $form['payment'] = [['amount' => $v['paid_amount'] ?? $v['final_total'], 'method' => $v['method'], 'account_id' => $v['account_id'] ?? null,
                        'paid_on' => $form['transaction_date'], 'note' => '']];
                }

                return $form;
            },
            'store' => [ExpenseController::class, 'store'], 'update' => [ExpenseController::class, 'update'], 'destroy' => [ExpenseController::class, 'destroy'],
            'actions' => fn ($t) => [$this->payAction($t, 'expense.add', 'expense.edit')],
        ];
    }

    private function expensePayment(): array
    {
        [, $method, , $account] = $this->payment(null, 0);

        return [$this->number('paid_amount', __('lang_v1.amount_paid_now'), ['help' => __('lang_v1.paid_in_full_if_empty')]), $method, $account];
    }

    private function category($id): ?string
    {
        static $names = [];
        $names[$this->b()] ??= ExpenseCategory::withTrashed()->where('business_id', $this->b())->pluck('name', 'id');

        return $names[$this->b()][$id] ?? null;
    }
}
