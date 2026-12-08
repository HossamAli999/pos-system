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

        return $this->paginated($query->paginate($this->perPage()), function ($t) {
            return $this->formatSell($t, false);
        });
    }

    public function show($id)
    {
        $this->requireAny(['sell.view', 'direct_sell.view', 'direct_sell.access', 'view_own_sell_only']);

        $sell = $this->baseQuery()
            ->with(['sell_lines', 'payment_lines'])
            ->findOrFail($id);

        return response()->json(['data' => $this->formatSell($sell, true)]);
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
            $row['lines'] = $t->sell_lines->map(function ($l) {
                return [
                    'id' => $l->id,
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
                    'paid_on' => (string) $p->paid_on,
                    'is_return' => (bool) $p->is_return,
                ];
            })->values();
        }

        return $row;
    }
}
