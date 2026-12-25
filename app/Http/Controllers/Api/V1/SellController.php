<?php

namespace App\Http\Controllers\Api\V1;

use App\Transaction;
use Illuminate\Http\Request;

class SellController extends ApiController
{
    public function index(Request $request)
    {
        $this->requireAny(['sell.view', 'direct_sell.view', 'direct_sell.access', 'view_own_sell_only']);

        $query = $this->baseQuery()->orderBy('transaction_date', 'desc');

        if (! empty($request->input('start_date'))) {
            $query->whereDate('transaction_date', '>=', $request->input('start_date'));
        }
        if (! empty($request->input('end_date'))) {
            $query->whereDate('transaction_date', '<=', $request->input('end_date'));
        }
        if (! empty($request->input('location_id'))) {
            $query->where('location_id', $request->input('location_id'));
        }
        if (! empty($request->input('payment_status'))) {
            $query->where('payment_status', $request->input('payment_status'));
        }
        if (! empty($request->input('contact_id'))) {
            $query->where('contact_id', $request->input('contact_id'));
        }
        $status = $request->input('status');
        if ($status == 'final') {
            $query->where('status', 'final');
        } elseif ($status == 'draft') {
            $query->where('status', 'draft')->whereNull('sub_status')->where('is_quotation', 0);
        } elseif ($status == 'quotation') {
            $query->where('status', 'draft')->where(fn ($w) => $w->where('sub_status', 'quotation')->orWhere('is_quotation', 1));
        }
        if ($q = trim((string) $request->input('q'))) {
            $query->where(function ($w) use ($q) {
                $w->where('invoice_no', 'like', "%{$q}%")
                    ->orWhereHas('contact', fn ($c) => $c->where('name', 'like', "%{$q}%")->orWhere('mobile', 'like', "%{$q}%"));
            });
        }
        $query->with('contact:id,name,mobile');

        return $this->paginated($query->paginate($this->perPage()), function ($t) {
            return $this->formatSell($t, false);
        });
    }

    public function show($id)
    {
        $this->requireAny(['sell.view', 'direct_sell.view', 'direct_sell.access', 'view_own_sell_only']);

        $sell = $this->baseQuery()
            ->with(['sell_lines.product:id,name,type', 'sell_lines.variations.product_variation', 'payment_lines', 'contact:id,name,mobile', 'location:id,name'])
            ->findOrFail($id);

        return response()->json(['data' => $this->formatSell($sell, true)]);
    }

    /** A one-time portal link to the printable invoice (opened in the app or shared). */
    public function invoice($id)
    {
        $this->requireAny(['sell.view', 'direct_sell.view', 'direct_sell.access', 'view_own_sell_only']);
        $sell = $this->baseQuery()->findOrFail($id);
        $url = app(\App\Utils\TransactionUtil::class)->getInvoiceUrl($sell->id, $this->businessId());

        return response()->json(['data' => ['url' => $url]]);
    }

    /**
     * A payment on a sale, through the portal's own payment form
     * (TransactionPaymentController::store): amount checks, the payment
     * status, account postings and the location rules are the portal's.
     */
    public function addPayment(Request $request, $id)
    {
        $this->requireAny(['sell.payments']);
        $request->validate([
            'amount' => 'required|numeric|gt:0',
            'method' => 'required|string',
            'paid_on' => 'nullable|date',
            'account_id' => 'nullable|integer',
            'note' => 'nullable|string|max:1000',
        ]);
        $sell = $this->baseQuery()->where('status', 'final')->findOrFail($id);
        if ($sell->payment_status == 'paid') {
            return response()->json(['message' => __('lang_v1.sale_already_paid')], 422);
        }
        $time_format = session('business.time_format') == 12 ? 'h:i A' : 'H:i';

        $sub = Request::create('/payments', 'POST', [
            'transaction_id' => $sell->id,
            'amount' => $request->input('amount'),
            'method' => $request->input('method'),
            'account_id' => $request->input('account_id'),
            'note' => $request->input('note', ''),
            'paid_on' => \Carbon::parse($request->input('paid_on', now()))->format(session('business.date_format').' '.$time_format),
        ]);
        $sub->setLaravelSession($request->session());
        $sub->setUserResolver(fn () => $request->user());
        app()->instance('request', $sub);
        try {
            app(\App\Http\Controllers\TransactionPaymentController::class)->store($sub);
        } finally {
            app()->instance('request', $request);
        }
        $status = session('status');
        if (empty($status['success'])) {
            return response()->json(['message' => $status['msg'] ?? __('messages.something_went_wrong')], 422);
        }

        return $this->show($sell->id);
    }

    /**
     * Mirrors the web sell list's visibility: own business, final/draft sells
     * only at permitted locations, and only own sells for view_own_sell_only users.
     */
    protected function baseQuery()
    {
        $user = auth()->user();
        $query = Transaction::where('business_id', $this->businessId())
            ->where('type', 'sell');

        $permitted_locations = $user->permitted_locations();
        if ($permitted_locations != 'all') {
            $query->whereIn('location_id', $permitted_locations);
        }

        if (! $user->can('direct_sell.view') && $user->can('view_own_sell_only')) {
            $query->where('created_by', $user->id);
        }

        return $query;
    }

    protected function formatSell($t, $detailed)
    {
        $row = [
            'id' => $t->id,
            'invoice_no' => $t->invoice_no,
            'status' => $t->status,
            'payment_status' => $t->payment_status,
            'transaction_date' => (string) $t->transaction_date,
            'contact_id' => $t->contact_id,
            'contact_name' => $t->contact->name ?? null,
            'contact_mobile' => $t->contact->mobile ?? null,
            'sub_status' => $t->sub_status,
            'is_quotation' => (bool) $t->is_quotation,
            'location_id' => $t->location_id,
            'total_before_tax' => (float) $t->total_before_tax,
            'tax_amount' => (float) $t->tax_amount,
            'discount_type' => $t->discount_type,
            'discount_amount' => (float) $t->discount_amount,
            'shipping_charges' => (float) $t->shipping_charges,
            'final_total' => (float) $t->final_total,
            'exchange_rate' => (float) $t->exchange_rate,
        ];

        if ($detailed) {
            $row['location_name'] = $t->location->name ?? null;
            $row['total_paid'] = (float) $t->payment_lines->sum(fn ($p) => $p->is_return ? -$p->amount : $p->amount);
            $row['due'] = max((float) $t->final_total - $row['total_paid'], 0);
            $row['additional_notes'] = $t->additional_notes;
            $row['staff_note'] = $t->staff_note;
            $row['lines'] = $t->sell_lines->whereNull('parent_sell_line_id')->map(function ($l) {
                $v = $l->variations;
                $name = $l->product->name ?? '';
                if (($l->product->type ?? '') == 'variable' && $v) {
                    $name .= ' - '.($v->product_variation->name ?? '').' - '.$v->name;
                }

                return [
                    'id' => $l->id,
                    'name' => $name,
                    'sku' => $v->sub_sku ?? null,
                    'line_discount_type' => $l->line_discount_type,
                    'line_discount_amount' => (float) $l->line_discount_amount,
                    'quantity_returned' => (float) $l->quantity_returned,
                    'product_id' => $l->product_id,
                    'variation_id' => $l->variation_id,
                    'quantity' => (float) $l->quantity,
                    'unit_price_exc_tax' => (float) $l->unit_price,
                    'unit_price_inc_tax' => (float) $l->unit_price_inc_tax,
                    'item_tax' => (float) $l->item_tax,
                ];
            })->values();
            $row['payments'] = $t->payment_lines->map(function ($p) {
                return [
                    'id' => $p->id,
                    'amount' => (float) $p->amount,
                    'method' => $p->method,
                    'payment_ref_no' => $p->payment_ref_no,
                    'note' => $p->note,
                    'paid_on' => (string) $p->paid_on,
                    'is_return' => (bool) $p->is_return,
                ];
            })->values();
        }

        return $row;
    }
}
