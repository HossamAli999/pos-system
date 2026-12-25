<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\StockAdjustmentController;
use App\Http\Controllers\StockTransferController;
use App\TaxRate;
use App\Transaction;
use App\Variation;
use Illuminate\Http\Request;

/**
 * Purchases, stock transfers and stock adjustments for the mobile app. The
 * app sends lines (variation, quantity, price); this builds the portal form
 * from them, with the totals worked out here, and saves it through the
 * portal controller, so stock, postings and every check are the portal's.
 */
class InventoryController extends ApiController
{
    /** Products for a purchase, transfer or adjustment: stock at the location and the purchase price. */
    public function variations(Request $request)
    {
        $this->requireAny(['purchase.create', 'purchase.update', 'sell.create', 'direct_sell.access', 'so.create', 'so.update', 'purchase_order.create', 'purchase_order.update', 'purchase_requisition.create']);
        $costs = auth()->user()->can('view_purchase_price') || auth()->user()->can('purchase.create') || auth()->user()->can('purchase_order.create');
        $business_id = $this->businessId();
        $location_id = (int) $request->input('location_id');
        $this->assertLocation($location_id);

        $query = Variation::join('products as p', 'p.id', '=', 'variations.product_id')
            ->join('product_locations as pl', fn ($j) => $j->on('pl.product_id', '=', 'p.id')->where('pl.location_id', $location_id))
            ->leftJoin('variation_location_details as vld', fn ($j) => $j->on('vld.variation_id', '=', 'variations.id')->where('vld.location_id', $location_id))
            ->leftJoin('product_variations as pv', 'pv.id', '=', 'variations.product_variation_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->leftJoin('tax_rates as tr', 'tr.id', '=', 'p.tax')
            ->where('p.business_id', $business_id)
            ->where('p.is_inactive', 0)
            ->whereIn('p.type', ['single', 'variable'])
            ->whereNull('variations.deleted_at');
        if ($request->boolean('stock_only')) {
            $query->where('p.enable_stock', 1);
        }
        if ($request->filled('code')) {
            $query->where($this->exactCode($request->input('code')));
        }
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($w) => $w->where('p.name', 'like', "%{$q}%")->orWhere('p.sku', 'like', "%{$q}%")->orWhere('variations.sub_sku', 'like', "%{$q}%"));
        }

        $page = $query->select(
            'p.id as product_id', 'p.name', 'p.type', 'p.enable_stock', 'p.sku',
            'variations.id as variation_id', 'variations.name as variation', 'variations.sub_sku',
            'variations.default_purchase_price', 'variations.dpp_inc_tax', 'variations.sell_price_inc_tax',
            'pv.name as product_variation', 'u.short_name as unit', 'u.allow_decimal', 'tr.amount as tax_rate', 'vld.qty_available'
        )->orderBy('p.name')->paginate($this->perPage());

        return $this->paginated($page, fn ($v) => [
            'product_id' => $v->product_id,
            'variation_id' => $v->variation_id,
            'name' => $v->type == 'variable' ? $v->name.' - '.$v->product_variation.' - '.$v->variation : $v->name,
            'sku' => $v->sub_sku ?: $v->sku,
            'unit' => $v->unit,
            'allow_decimal' => (bool) $v->allow_decimal,
            'purchase_price' => $costs ? (float) $v->default_purchase_price : 0.0,
            'purchase_price_inc_tax' => $costs ? (float) $v->dpp_inc_tax : 0.0,
            'tax_rate' => (float) ($v->tax_rate ?? 0),
            'sell_price_inc_tax' => (float) $v->sell_price_inc_tax,
            'enable_stock' => (bool) $v->enable_stock,
            'qty_available' => $v->enable_stock ? (float) $v->qty_available : null,
        ]);
    }

    // ---------------------------------------------------------------- purchases

    public function purchases(Request $request)
    {
        $this->requireAny(['purchase.view', 'purchase.create', 'view_own_purchase']);
        $query = $this->scoped('purchase')->with('contact:id,name,supplier_business_name', 'location:id,name')
            ->orderByDesc('transaction_date');
        if (! auth()->user()->can('purchase.view') && auth()->user()->can('view_own_purchase')) {
            $query->where('created_by', auth()->id());
        }
        foreach (['status', 'payment_status', 'location_id', 'contact_id'] as $f) {
            if ($request->filled($f)) {
                $query->where($f, $request->input($f));
            }
        }
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($w) => $w->where('ref_no', 'like', "%{$q}%")
                ->orWhereHas('contact', fn ($c) => $c->where('name', 'like', "%{$q}%")->orWhere('supplier_business_name', 'like', "%{$q}%")));
        }

        return $this->paginated($query->paginate($this->perPage()), fn ($t) => $this->row($t));
    }

    public function purchase($id)
    {
        $this->requireAny(['purchase.view', 'view_own_purchase']);
        $query = $this->scoped('purchase');
        if (! auth()->user()->can('purchase.view')) {
            $query->where('created_by', auth()->id());
        }

        return $this->purchaseAnswer($query->findOrFail($id));
    }

    /** A purchase in full. Quantities and prices are in the unit each line was bought in. */
    private function purchaseAnswer(Transaction $t)
    {
        $t->load(['contact:id,name,supplier_business_name,mobile', 'location:id,name', 'payment_lines', 'return_parent',
            'purchase_lines.product:id,name,type,enable_stock,unit_id', 'purchase_lines.product.unit', 'purchase_lines.sub_unit',
            'purchase_lines.variations.product_variation']);
        $taxes = TaxRate::where('business_id', $this->businessId())->pluck('amount', 'id');
        $stock = \DB::table('variation_location_details')->where('location_id', $t->location_id)
            ->whereIn('variation_id', $t->purchase_lines->pluck('variation_id'))->pluck('qty_available', 'variation_id');

        $row = $this->row($t);
        $row['lines'] = $t->purchase_lines->map(function ($l) use ($taxes, $stock) {
            $unit = $this->unitsIn($l);
            $returnable = (float) $l->quantity;
            if ($l->product->enable_stock ?? false) {
                $returnable = min($returnable, (float) $l->quantity_returned + max((float) ($stock[$l->variation_id] ?? 0), 0));
            }

            return [
                'id' => $l->id,
                'variation_id' => $l->variation_id,
                'name' => $this->lineName($l),
                'unit' => $l->sub_unit->short_name ?? ($l->product->unit->short_name ?? null),
                'quantity' => (float) $l->quantity / $unit,
                'price_before_discount' => (float) $l->pp_without_discount * $unit,
                'discount_percent' => (float) $l->discount_percent,
                'tax_rate' => (float) ($taxes[$l->tax_id] ?? 0),
                'purchase_price' => (float) $l->purchase_price * $unit,
                'purchase_price_inc_tax' => (float) $l->purchase_price_inc_tax * $unit,
                'quantity_returned' => (float) $l->quantity_returned / $unit,
                // the most that may be returned in all: bought, and still in stock
                'returnable' => $returnable / $unit,
            ];
        })->values();
        $row['payments'] = $this->payments($t);
        $row['shipping_charges'] = (float) $t->shipping_charges;
        $row['additional_expenses'] = $this->additionalExpenses($t);
        $row['discount_type'] = $t->discount_type;
        $row['discount_amount'] = (float) $t->discount_amount;
        $row['tax_amount'] = (float) $t->tax_amount;
        $row['tax_rate'] = (float) ($taxes[$t->tax_id] ?? 0);
        $row['additional_notes'] = $t->additional_notes;
        $row['return'] = $t->return_parent ? [
            'ref_no' => $t->return_parent->ref_no, 'final_total' => (float) $t->return_parent->final_total,
            'transaction_date' => (string) $t->return_parent->transaction_date,
        ] : null;

        $user = auth()->user();
        $row['can_edit'] = $user->can('purchase.update');
        $row['edit_blocked'] = $this->editBlocked($t);
        // bought in another currency: its form, with the exchange rate, is on the portal
        $row['edit_in_portal'] = $this->inOtherCurrency($t);
        $row['can_return'] = $user->can('purchase.update') && $t->status == 'received';
        $row['can_delete'] = $user->can('purchase.delete');

        return response()->json(['data' => $row]);
    }

    public function storePurchase(Request $request)
    {
        $this->requireAny(['purchase.create']);
        $request->validate($this->purchaseRules() + [
            'location_id' => 'required|integer',
            'payment' => 'nullable|array',
            'payment.amount' => 'nullable|numeric|min:0',
            'payment.method' => 'nullable|string',
            'payment.account_id' => 'nullable|integer',
            'ref_no' => 'nullable|string|max:191',
        ]);
        $pay = (array) $request->input('payment', []);
        $form = $this->purchaseForm($request) + [
            'ref_no' => (string) $request->input('ref_no', ''), 'transaction_date' => $this->formDate(),
            'location_id' => $request->input('location_id'), 'tax_id' => '',
            'payment' => [['amount' => (float) ($pay['amount'] ?? 0), 'method' => $pay['method'] ?? 'cash',
                'account_id' => $pay['account_id'] ?? null, 'paid_on' => $this->formDate(), 'note' => '']],
        ];

        return $this->saveThrough($request, '/purchases', $form, 'purchase',
            fn ($sub) => app(PurchaseController::class)->store($sub), fn ($id) => $this->purchaseAnswer(Transaction::findOrFail($id)));
    }

    /** Changes a purchase. What the app does not show (dates, lots, order tax, extra expenses…) is kept as it is. */
    public function updatePurchase(Request $request, $id)
    {
        $this->requireAny(['purchase.update']);
        $request->validate($this->purchaseRules() + ['lines.*.id' => 'nullable|integer|distinct']);
        $t = $this->ownPurchase($id);
        if ($blocked = $this->editBlocked($t)) {
            return $this->refused(['msg' => $blocked]);
        }
        if ($this->inOtherCurrency($t)) {
            return $this->refused(['msg' => __('lang_v1.purchase_edit_on_portal')]);
        }

        $form = $this->purchaseForm($request, $t) + [
            'ref_no' => $t->ref_no, 'transaction_date' => $this->formDate($t->transaction_date), 'tax_id' => $t->tax_id,
            'pay_term_number' => $t->pay_term_number, 'pay_term_type' => $t->pay_term_type, 'shipping_details' => $t->shipping_details,
        ];
        foreach (['custom_field_1', 'custom_field_2', 'custom_field_3', 'custom_field_4', 'shipping_custom_field_1', 'shipping_custom_field_2',
            'shipping_custom_field_3', 'shipping_custom_field_4', 'shipping_custom_field_5', ] as $field) {
            $form[$field] = $t->$field;
        }
        foreach (range(1, 4) as $i) {
            $form['additional_expense_key_'.$i] = $t->{'additional_expense_key_'.$i};
            $form['additional_expense_value_'.$i] = (float) $t->{'additional_expense_value_'.$i};
        }

        $result = $this->portal($request, '/purchases/'.$t->id, $form, fn ($sub) => app(PurchaseController::class)->update($sub, $t->id));
        if (! $result['success']) {
            return $this->refused($result);
        }

        return $this->purchaseAnswer($t->fresh());
    }

    public function deletePurchase(Request $request, $id)
    {
        $this->requireAny(['purchase.delete']);
        $t = $this->ownPurchase($id);
        $result = $this->portal($request, '/purchases/'.$t->id, [], fn () => app(PurchaseController::class)->destroy($t->id), true);

        return $result['success'] ? response()->json(['message' => $result['msg']]) : $this->refused($result);
    }

    /**
     * What has been returned of a purchase, line by line: the total so far,
     * not what to add to it, as on the portal's return form.
     */
    public function returnPurchase(Request $request, $id)
    {
        $this->requireAny(['purchase.update']);
        $request->validate(['lines' => 'required|array|min:1', 'lines.*.id' => 'required|integer|distinct', 'lines.*.quantity' => 'required|numeric|min:0']);
        $t = $this->ownPurchase($id);
        if ($t->status != 'received') {
            return $this->refused(['msg' => __('lang_v1.return_only_received')]);
        }
        $lines = $t->purchase_lines()->get()->keyBy('id');
        // a line left out keeps what was returned of it
        $returns = $lines->map(fn ($l) => (float) $l->quantity_returned / $this->unitsIn($l))->all();
        foreach ($request->input('lines') as $line) {
            abort_unless($lines->has($line['id']), 404);
            $returns[$line['id']] = (float) $line['quantity'];
        }
        $before = Transaction::where('type', 'purchase_return')->where('return_parent_id', $t->id)->first();
        if (! $before && array_sum($returns) <= 0) {
            return $this->refused(['msg' => __('lang_v1.error_return_no_lines')]);
        }

        $result = $this->portal($request, '/purchase-return', ['transaction_id' => $t->id, 'returns' => $returns, 'ref_no' => $before->ref_no ?? ''],
            fn ($sub) => app(\App\Http\Controllers\PurchaseReturnController::class)->store($sub));
        if (! $result['success']) {
            return $this->refused($result);
        }

        return $this->purchaseAnswer($t->fresh());
    }

    private function purchaseRules(): array
    {
        return [
            'contact_id' => 'required|integer',
            'status' => 'required|in:received,pending,ordered',
            'lines' => 'required|array|min:1',
            'lines.*.variation_id' => 'required|integer',
            'lines.*.quantity' => 'required|numeric|gt:0',
            'lines.*.purchase_price' => 'required|numeric|min:0',
            'lines.*.discount_percent' => 'nullable|numeric|min:0|max:100',
            'discount_type' => 'nullable|in:fixed,percentage',
            'discount_amount' => 'nullable|numeric|min:0',
            'shipping_charges' => 'nullable|numeric|min:0',
            'additional_notes' => 'nullable|string|max:2000',
        ];
    }

    /** The lines and totals of the portal's purchase form. [$t] is the purchase being changed. */
    public function purchaseForm(Request $request, ?Transaction $t = null): array
    {
        $business_id = $this->businessId();
        $old = $t ? $t->purchase_lines()->with('sub_unit')->get()->keyBy('id') : collect();
        $variations = $this->variationsFor($request->input('lines'));
        $taxes = TaxRate::where('business_id', $business_id)->pluck('amount', 'id');

        $purchases = [];
        $total_before_tax = 0;
        foreach (array_values($request->input('lines')) as $line) {
            $was = empty($line['id']) ? null : $old->get($line['id']);
            if (! empty($line['id']) && (! $was || $was->variation_id != $line['variation_id'])) {
                abort(404);
            }
            $v = $variations[$line['variation_id']];
            $unit = $was ? $this->unitsIn($was) : 1;
            // a line keeps the tax it was bought with
            $tax_id = $was ? $was->tax_id : $v->tax_id;
            $rate = (float) ($taxes[$tax_id] ?? 0);
            $price = (float) $line['purchase_price'];
            $discount = (float) ($line['discount_percent'] ?? 0);
            $net = $price * (1 - $discount / 100);
            $tax = $net * $rate / 100;
            $qty = (float) $line['quantity'];
            $total_before_tax += ($net + $tax) * $qty;
            $row = [
                'product_id' => $v->product_id, 'variation_id' => $v->id, 'quantity' => $qty,
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $was->sub_unit_id ?? $v->unit_id,
                'pp_without_discount' => $price, 'discount_percent' => $discount, 'purchase_price' => $net,
                'purchase_line_tax_id' => $was || $rate ? $tax_id : '', 'item_tax' => $tax, 'purchase_price_inc_tax' => $net + $tax,
                // the selling price stays as it is (the form's field holds it with tax)
                'profit_percent' => (float) $v->profit_percent, 'default_sell_price' => (float) $v->sell_price_inc_tax * $unit,
            ];
            // the order or requisition line this one comes from
            $row += array_intersect_key($line, ['purchase_order_line_id' => 1, 'purchase_requisition_line_id' => 1]);
            if ($was) {
                $row += [
                    'purchase_line_id' => $was->id, 'purchase_order_line_id' => $was->purchase_order_line_id,
                    'purchase_requisition_line_id' => $was->purchase_requisition_line_id, 'lot_number' => $was->lot_number,
                    'mfg_date' => $this->formDay($was->mfg_date), 'exp_date' => $this->formDay($was->exp_date),
                    'secondary_unit_quantity' => (float) $was->secondary_unit_quantity,
                ];
            }
            $purchases[] = $row;
        }
        $discount_type = $request->input('discount_type') ?: '';
        $discount_amount = (float) $request->input('discount_amount', 0);
        $discount = $discount_type == 'percentage' ? $total_before_tax * $discount_amount / 100 : ($discount_type == 'fixed' ? $discount_amount : 0);
        $shipping = (float) $request->input('shipping_charges', 0);
        $order_tax = $t ? app(\App\Utils\ReturnUtil::class)->taxOn($business_id, $t->tax_id, max($total_before_tax - $discount, 0)) : 0.0;

        return [
            'contact_id' => $request->input('contact_id'), 'status' => $request->input('status'), 'exchange_rate' => 1,
            'purchases' => $purchases,
            'total_before_tax' => $total_before_tax, 'discount_type' => $discount_type, 'discount_amount' => $discount_amount,
            'tax_amount' => $order_tax, 'shipping_charges' => $shipping,
            'final_total' => max($total_before_tax - $discount + $order_tax + $shipping + ($t ? $this->additionalExpenses($t) : 0), 0),
            'additional_notes' => (string) $request->input('additional_notes', ''),
        ];
    }

    /** A purchase the user may open: at their locations, and their own when that is all they may see. */
    private function ownPurchase($id): Transaction
    {
        $query = $this->scoped('purchase');
        if (! auth()->user()->can('purchase.view') && auth()->user()->can('view_own_purchase')) {
            $query->where('created_by', auth()->id());
        }

        return $query->findOrFail($id);
    }

    /** Why a purchase may no longer be changed, as the portal says it; null when it may. */
    private function editBlocked(Transaction $t): ?string
    {
        $util = app(\App\Utils\TransactionUtil::class);
        $days = session('business.transaction_edit_days');
        if (! $util->canBeEdited($t, $days)) {
            return __('messages.transaction_edit_not_allowed', ['days' => $days]);
        }

        return $util->isReturnExist($t->id) ? __('lang_v1.return_exist') : null;
    }

    private function inOtherCurrency(Transaction $t): bool
    {
        return session('business.purchase_in_diff_currency') == 1 || ! in_array((float) $t->exchange_rate, [0.0, 1.0], true);
    }

    private function additionalExpenses(Transaction $t): float
    {
        return (float) collect(range(1, 4))->sum(fn ($i) => (float) $t->{'additional_expense_value_'.$i});
    }

    /** How many stock units one unit of this line holds (12 when it was bought by the dozen). */
    private function unitsIn($line): float
    {
        return (float) ($line->sub_unit->base_unit_multiplier ?? 1) ?: 1.0;
    }

    private function formDay($date): ?string
    {
        return empty($date) ? null : \Carbon::parse($date)->format(session('business.date_format'));
    }

    /** A payment on a purchase, through the portal's payment form. */
    public function payPurchase(Request $request, $id)
    {
        $this->requireAny(['purchase.payments']);
        $request->validate(['amount' => 'required|numeric|gt:0', 'method' => 'required|string',
            'account_id' => 'nullable|integer', 'note' => 'nullable|string|max:1000']);
        $t = $this->ownPurchase($id);
        if ($t->payment_status == 'paid') {
            return response()->json(['message' => __('lang_v1.sale_already_paid')], 422);
        }
        $result = $this->portal($request, '/payments', [
            'transaction_id' => $t->id, 'amount' => $request->input('amount'), 'method' => $request->input('method'),
            'account_id' => $request->input('account_id'), 'note' => (string) $request->input('note', ''), 'paid_on' => $this->formDate(),
        ], fn ($sub) => app(\App\Http\Controllers\TransactionPaymentController::class)->store($sub));
        if (! $result['success']) {
            return $this->refused($result);
        }

        return $this->purchaseAnswer($t->fresh());
    }

    // ---------------------------------------------------------------- transfers

    public function transfers(Request $request)
    {
        $this->requireAny(['purchase.view', 'purchase.create']);
        $query = Transaction::where('transactions.business_id', $this->businessId())->where('transactions.type', 'sell_transfer')
            ->join('transactions as t2', 't2.transfer_parent_id', '=', 'transactions.id')
            ->leftJoin('business_locations as l1', 'l1.id', '=', 'transactions.location_id')
            ->leftJoin('business_locations as l2', 'l2.id', '=', 't2.location_id')
            ->select('transactions.*', 't2.location_id as to_location_id', 'l1.name as from_name', 'l2.name as to_name')
            ->orderByDesc('transactions.transaction_date');
        $permitted = auth()->user()->permitted_locations();
        if ($permitted != 'all') {
            $query->where(fn ($w) => $w->whereIn('transactions.location_id', $permitted)->orWhereIn('t2.location_id', $permitted));
        }
        if ($q = trim((string) $request->input('q'))) {
            $query->where('transactions.ref_no', 'like', "%{$q}%");
        }

        return $this->paginated($query->paginate($this->perPage()), fn ($t) => [
            'id' => $t->id,
            'ref_no' => $t->ref_no,
            'transaction_date' => (string) $t->transaction_date,
            'status' => $t->status,
            'from_location_id' => $t->location_id,
            'from_location' => $t->from_name,
            'to_location_id' => $t->to_location_id,
            'to_location' => $t->to_name,
            'final_total' => (float) $t->final_total,
            'shipping_charges' => (float) $t->shipping_charges,
        ]);
    }

    public function storeTransfer(Request $request)
    {
        $this->requireAny(['purchase.create']);
        $request->validate([
            'location_id' => 'required|integer',
            'transfer_location_id' => 'required|integer|different:location_id',
            'status' => 'required|in:pending,in_transit,completed',
            'lines' => 'required|array|min:1',
            'lines.*.variation_id' => 'required|integer',
            'lines.*.quantity' => 'required|numeric|gt:0',
            'shipping_charges' => 'nullable|numeric|min:0',
            'additional_notes' => 'nullable|string|max:2000',
        ]);
        $this->assertLocation($request->input('location_id'));
        $this->assertLocation($request->input('transfer_location_id'));
        [$products, $total] = $this->stockLines($request->input('lines'));
        $shipping = (float) $request->input('shipping_charges', 0);

        $form = [
            'transaction_date' => $this->formDate(), 'status' => $request->input('status'), 'ref_no' => '',
            'location_id' => $request->input('location_id'), 'transfer_location_id' => $request->input('transfer_location_id'),
            'products' => $products, 'shipping_charges' => $shipping, 'final_total' => $total + $shipping,
            'additional_notes' => (string) $request->input('additional_notes', ''),
        ];

        return $this->saveThrough($request, '/stock-transfers', $form, 'sell_transfer',
            fn ($sub) => app(StockTransferController::class)->store($sub), fn ($id) => response()->json(['data' => ['id' => $id]]));
    }

    // ---------------------------------------------------------------- adjustments

    public function adjustments(Request $request)
    {
        $this->requireAny(['purchase.view', 'purchase.create']);
        $query = $this->scoped('stock_adjustment')->with('location:id,name')->orderByDesc('transaction_date');
        if ($q = trim((string) $request->input('q'))) {
            $query->where('ref_no', 'like', "%{$q}%");
        }

        return $this->paginated($query->paginate($this->perPage()), fn ($t) => [
            'id' => $t->id,
            'ref_no' => $t->ref_no,
            'transaction_date' => (string) $t->transaction_date,
            'location' => $t->location->name ?? null,
            'adjustment_type' => $t->adjustment_type,
            'final_total' => (float) $t->final_total,
            'total_amount_recovered' => (float) $t->total_amount_recovered,
            'additional_notes' => $t->additional_notes,
        ]);
    }

    public function storeAdjustment(Request $request)
    {
        $this->requireAny(['purchase.create']);
        $request->validate([
            'location_id' => 'required|integer',
            'adjustment_type' => 'required|in:normal,abnormal',
            'lines' => 'required|array|min:1',
            'lines.*.variation_id' => 'required|integer',
            'lines.*.quantity' => 'required|numeric|gt:0',
            'total_amount_recovered' => 'nullable|numeric|min:0',
            'additional_notes' => 'nullable|string|max:2000',
        ]);
        $this->assertLocation($request->input('location_id'));
        [$products, $total] = $this->stockLines($request->input('lines'));

        $form = [
            'location_id' => $request->input('location_id'), 'transaction_date' => $this->formDate(), 'ref_no' => '',
            'adjustment_type' => $request->input('adjustment_type'), 'final_total' => $total, 'products' => $products,
            'total_amount_recovered' => (float) $request->input('total_amount_recovered', 0),
            'additional_notes' => (string) $request->input('additional_notes', ''),
        ];

        return $this->saveThrough($request, '/stock-adjustments', $form, 'stock_adjustment',
            fn ($sub) => app(StockAdjustmentController::class)->store($sub), fn ($id) => response()->json(['data' => ['id' => $id]]));
    }

    // ---------------------------------------------------------------- helpers

    /** Saves a form through a portal controller and answers with the new record. */
    private function saveThrough(Request $request, string $uri, array $form, string $type, callable $store, callable $show)
    {
        $before = (int) Transaction::max('id');
        $result = $this->portal($request, $uri, $form, $store);
        $id = Transaction::where('business_id', $this->businessId())->where('type', $type)
            ->where('created_by', auth()->id())->where('id', '>', $before)->max('id');
        if (! $result['success'] || empty($id)) {
            return $this->refused($result);
        }

        return $show($id)->setStatusCode(201);
    }

    /** The business's variations for these lines; another business's is refused. */
    private function variationsFor(array $lines)
    {
        $ids = collect($lines)->pluck('variation_id')->unique();
        $variations = Variation::join('products as p', 'p.id', '=', 'variations.product_id')
            ->where('p.business_id', $this->businessId())->whereIn('variations.id', $ids)
            ->select('variations.*', 'p.type as product_type', 'p.enable_stock', 'p.unit_id', 'p.tax as tax_id')
            ->get()->keyBy('id');
        if ($variations->count() != $ids->count()) {
            throw new \App\Exceptions\CrossBusinessReferenceException();
        }

        return $variations;
    }

    /** Lines of a transfer or adjustment, valued at the purchase price as the portal form does. */
    private function stockLines(array $lines): array
    {
        $variations = $this->variationsFor($lines);
        $products = [];
        $total = 0;
        foreach (array_values($lines) as $line) {
            $v = $variations[$line['variation_id']];
            if (! $v->enable_stock) {
                throw new \InvalidArgumentException(__('lang_v1.stock_not_tracked', ['name' => $v->name]));
            }
            $qty = (float) $line['quantity'];
            $price = (float) $v->default_purchase_price;
            $total += $qty * $price;
            $products[] = [
                'product_id' => $v->product_id, 'variation_id' => $v->id, 'enable_stock' => 1, 'quantity' => $qty,
                'base_unit_multiplier' => 1, 'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id,
                'unit_price' => $price, 'price' => $qty * $price,
            ];
        }

        return [$products, $total];
    }

    /** Transactions of a type in this business at the user's locations. */
    private function scoped(string $type)
    {
        $query = Transaction::where('business_id', $this->businessId())->where('type', $type);
        $permitted = auth()->user()->permitted_locations();
        if ($permitted != 'all') {
            $query->whereIn('location_id', $permitted);
        }

        return $query;
    }

    private function row($t): array
    {
        $paid = (float) $t->payment_lines()->sum('amount');

        return [
            'id' => $t->id,
            'ref_no' => $t->ref_no,
            'transaction_date' => (string) $t->transaction_date,
            'status' => $t->status,
            'payment_status' => $t->payment_status,
            'contact_id' => $t->contact_id,
            'contact_name' => $t->contact->supplier_business_name ?? null ?: ($t->contact->name ?? null),
            'location_id' => $t->location_id,
            'location_name' => $t->location->name ?? null,
            'final_total' => (float) $t->final_total,
            'total_paid' => $paid,
            'due' => max((float) $t->final_total - $paid, 0),
        ];
    }

    private function payments($t)
    {
        return $t->payment_lines->map(fn ($p) => [
            'id' => $p->id, 'amount' => (float) $p->amount, 'method' => $p->method, 'paid_on' => (string) $p->paid_on,
            'payment_ref_no' => $p->payment_ref_no, 'note' => $p->note,
        ])->values();
    }

    private function lineName($l): string
    {
        $name = $l->product->name ?? '';
        $v = $l->variations;
        if (($l->product->type ?? '') == 'variable' && $v) {
            $name .= ' - '.($v->product_variation->name ?? '').' - '.$v->name;
        }

        return $name;
    }
}
