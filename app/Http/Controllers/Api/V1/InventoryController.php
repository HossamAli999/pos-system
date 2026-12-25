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
        $this->requireAny(['purchase.create', 'purchase.update']);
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
            'purchase_price' => (float) $v->default_purchase_price,
            'purchase_price_inc_tax' => (float) $v->dpp_inc_tax,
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
        $t = $query->with(['contact:id,name,supplier_business_name,mobile', 'location:id,name', 'payment_lines',
            'purchase_lines.product:id,name,type', 'purchase_lines.variations.product_variation'])->findOrFail($id);

        $row = $this->row($t);
        $row['lines'] = $t->purchase_lines->map(fn ($l) => [
            'name' => $this->lineName($l),
            'quantity' => (float) $l->quantity,
            'purchase_price' => (float) $l->purchase_price,
            'purchase_price_inc_tax' => (float) $l->purchase_price_inc_tax,
            'quantity_returned' => (float) $l->quantity_returned,
        ])->values();
        $row['payments'] = $this->payments($t);
        $row['shipping_charges'] = (float) $t->shipping_charges;
        $row['discount_type'] = $t->discount_type;
        $row['discount_amount'] = (float) $t->discount_amount;
        $row['additional_notes'] = $t->additional_notes;

        return response()->json(['data' => $row]);
    }

    public function storePurchase(Request $request)
    {
        $this->requireAny(['purchase.create']);
        $request->validate([
            'location_id' => 'required|integer',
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
            'payment' => 'nullable|array',
            'payment.amount' => 'nullable|numeric|min:0',
            'payment.method' => 'nullable|string',
            'payment.account_id' => 'nullable|integer',
            'additional_notes' => 'nullable|string|max:2000',
            'ref_no' => 'nullable|string|max:191',
        ]);
        $business_id = $this->businessId();
        $variations = $this->variationsFor($request->input('lines'));
        $taxes = TaxRate::where('business_id', $business_id)->pluck('amount', 'id');

        $purchases = [];
        $total_before_tax = 0;
        foreach (array_values($request->input('lines')) as $line) {
            $v = $variations[$line['variation_id']];
            $rate = (float) ($taxes[$v->tax_id] ?? 0);
            $price = (float) $line['purchase_price'];
            $discount = (float) ($line['discount_percent'] ?? 0);
            $net = $price * (1 - $discount / 100);
            $tax = $net * $rate / 100;
            $qty = (float) $line['quantity'];
            $total_before_tax += ($net + $tax) * $qty;
            $purchases[] = [
                'product_id' => $v->product_id, 'variation_id' => $v->id, 'quantity' => $qty,
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id,
                'pp_without_discount' => $price, 'discount_percent' => $discount, 'purchase_price' => $net,
                'purchase_line_tax_id' => $rate ? $v->tax_id : '', 'item_tax' => $tax, 'purchase_price_inc_tax' => $net + $tax,
                // the selling price stays as it is
                'profit_percent' => (float) $v->profit_percent, 'default_sell_price' => (float) $v->default_sell_price,
            ];
        }
        $discount_type = $request->input('discount_type') ?: '';
        $discount_amount = (float) $request->input('discount_amount', 0);
        $discount = $discount_type == 'percentage' ? $total_before_tax * $discount_amount / 100 : ($discount_type == 'fixed' ? $discount_amount : 0);
        $shipping = (float) $request->input('shipping_charges', 0);
        $final_total = max($total_before_tax - $discount + $shipping, 0);
        $pay = (array) $request->input('payment', []);

        $form = [
            'contact_id' => $request->input('contact_id'), 'ref_no' => (string) $request->input('ref_no', ''),
            'transaction_date' => $this->formDate(), 'status' => $request->input('status'),
            'location_id' => $request->input('location_id'), 'exchange_rate' => 1,
            'purchases' => $purchases,
            'total_before_tax' => $total_before_tax, 'discount_type' => $discount_type, 'discount_amount' => $discount_amount,
            'tax_id' => '', 'tax_amount' => 0, 'shipping_charges' => $shipping, 'final_total' => $final_total,
            'additional_notes' => (string) $request->input('additional_notes', ''),
            'payment' => [['amount' => (float) ($pay['amount'] ?? 0), 'method' => $pay['method'] ?? 'cash',
                'account_id' => $pay['account_id'] ?? null, 'paid_on' => $this->formDate(), 'note' => '']],
        ];

        return $this->saveThrough($request, '/purchases', $form, 'purchase',
            fn ($sub) => app(PurchaseController::class)->store($sub), fn ($id) => $this->purchase($id));
    }

    /** A payment on a purchase, through the portal's payment form. */
    public function payPurchase(Request $request, $id)
    {
        $this->requireAny(['purchase.payments']);
        $request->validate(['amount' => 'required|numeric|gt:0', 'method' => 'required|string',
            'account_id' => 'nullable|integer', 'note' => 'nullable|string|max:1000']);
        $t = $this->scoped('purchase')->findOrFail($id);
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

        return $this->purchase($t->id);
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
