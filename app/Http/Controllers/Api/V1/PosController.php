<?php

namespace App\Http\Controllers\Api\V1;

use App\BusinessLocation;
use App\CashRegister;
use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\SellPosController;
use App\Product;
use App\TaxRate;
use App\Utils\CashRegisterUtil;
use App\Utils\ContactUtil;
use App\Utils\TransactionUtil;
use App\Variation;
use Illuminate\Http\Request;

/**
 * The POS for the mobile app. Sales and the cash register run through the
 * portal's own controllers (SellPosController::store, CashRegisterController),
 * so totals, stock, payments, journal postings, price and discount
 * permissions and every check are the portal's, unchanged.
 */
class PosController extends ApiController
{
    public function __construct(
        private TransactionUtil $transactionUtil,
        private CashRegisterUtil $cashRegisterUtil,
        private ContactUtil $contactUtil
    ) {
    }

    /** The user's open register (or null) and what is in it. */
    public function register()
    {
        $this->requireAny(['sell.create']);

        return response()->json(['data' => $this->registerData()]);
    }

    public function openRegister(Request $request)
    {
        $this->requireAny(['sell.create']);
        $request->validate(['location_id' => 'required|integer', 'amount' => 'nullable|numeric|min:0']);

        $this->portal($request, '/cash-register', ['location_id' => $request->input('location_id'), 'amount' => (float) $request->input('amount', 0)],
            fn ($sub) => app(CashRegisterController::class)->store($sub));
        $data = $this->registerData();
        if (empty($data)) {
            return response()->json(['message' => session('status.msg') ?: __('cash_register.error_location')], 422);
        }

        return response()->json(['data' => $data]);
    }

    public function closeRegister(Request $request)
    {
        $this->requireAny(['close_cash_register']);
        $request->validate([
            'closing_amount' => 'required|numeric|min:0',
            'total_card_slips' => 'nullable|integer|min:0',
            'total_cheques' => 'nullable|integer|min:0',
            'closing_note' => 'nullable|string|max:1000',
        ]);
        if (empty($this->registerData())) {
            return response()->json(['message' => __('cash_register.no_open_register')], 422);
        }
        $this->portal($request, '/cash-register/close-register', [
            'user_id' => auth()->id(),
            'closing_amount' => (float) $request->input('closing_amount'),
            'total_card_slips' => $request->input('total_card_slips'),
            'total_cheques' => $request->input('total_cheques'),
            'closing_note' => $request->input('closing_note'),
        ], fn ($sub) => app(CashRegisterController::class)->postCloseRegister($sub));

        return response()->json(['data' => $this->registerData(), 'message' => session('status.msg')]);
    }

    /** Payment methods with their default accounts, the walk-in customer and what the user may change. */
    public function settings(Request $request)
    {
        $this->requireAny(['sell.create']);
        $business_id = $this->businessId();
        $location_id = $request->input('location_id');
        $location = ! empty($location_id) ? BusinessLocation::where('business_id', $business_id)->find($location_id) : null;
        if (! empty($location_id) && (empty($location) || ! \App\User::can_access_this_location($location_id, $business_id))) {
            abort(403, 'Unauthorized action.');
        }

        $accounts = ! empty($location->default_payment_accounts) ? json_decode($location->default_payment_accounts, true) : [];
        $methods = collect($this->transactionUtil->payment_types($location_id, false, $business_id))
            ->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'account_id' => $accounts[$key]['account'] ?? null])
            ->values();
        $walk_in = $this->contactUtil->getWalkInCustomer($business_id, false);
        $pos_settings = json_decode((string) session('business.pos_settings'), true) ?: [];

        return response()->json(['data' => [
            'payment_methods' => $methods,
            'walk_in_customer' => $walk_in ? ['id' => $walk_in->id, 'name' => $walk_in->name] : null,
            'can_edit_price' => auth()->user()->can('edit_product_price_from_pos_screen'),
            'can_edit_discount' => auth()->user()->can('edit_product_discount_from_pos_screen'),
            'can_print' => auth()->user()->can('print_invoice'),
            'allow_overselling' => ! empty($pos_settings['allow_overselling']),
            'sell_price_tax' => session('business.sell_price_tax'),
        ]]);
    }

    /** Sellable products at a location, with price and stock there. */
    public function products(Request $request)
    {
        $this->requireAny(['sell.create']);
        $business_id = $this->businessId();
        $location_id = (int) $request->input('location_id');
        if (empty($location_id) || ! \App\User::can_access_this_location($location_id, $business_id)) {
            abort(403, 'Unauthorized action.');
        }

        $query = Variation::join('products as p', 'p.id', '=', 'variations.product_id')
            ->join('product_locations as pl', function ($j) use ($location_id) {
                $j->on('pl.product_id', '=', 'p.id')->where('pl.location_id', $location_id);
            })
            ->leftJoin('variation_location_details as vld', function ($j) use ($location_id) {
                $j->on('vld.variation_id', '=', 'variations.id')->where('vld.location_id', $location_id);
            })
            ->leftJoin('product_variations as pv', 'pv.id', '=', 'variations.product_variation_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->leftJoin('tax_rates as tr', 'tr.id', '=', 'p.tax')
            ->where('p.business_id', $business_id)
            ->where('p.is_inactive', 0)
            ->where('p.not_for_selling', 0)
            ->whereIn('p.type', ['single', 'variable'])
            ->whereNull('variations.deleted_at');

        if ($q = trim((string) $request->input('q'))) {
            $query->where(function ($w) use ($q) {
                $w->where('p.name', 'like', "%{$q}%")->orWhere('p.sku', 'like', "%{$q}%")->orWhere('variations.sub_sku', 'like', "%{$q}%");
            });
        }
        $scanned = 1.0;
        if ($request->filled('code')) {
            $code = $request->input('code');
            $label = null;
            if (! (clone $query)->where($this->exactCode($code))->exists() && ! empty(session('business.weighing_scale_setting')['product_sku_length'])) {
                $label = app(\App\Utils\ProductUtil::class)->parseWeighingBarcode($code);
            }
            if (! empty($label['success'])) {
                $query->where('variations.id', $label['variation_id']);
                $scanned = (float) $label['qty'];
            } else {
                $query->where($this->exactCode($code));
            }
        }
        if ($category = $request->input('category_id')) {
            $query->where(fn ($w) => $w->where('p.category_id', $category)->orWhere('p.sub_category_id', $category));
        }

        $page = $query->select(
            'p.id as product_id', 'p.name', 'p.type', 'p.enable_stock', 'p.sku', 'p.image', 'p.tax_type',
            'variations.id as variation_id', 'variations.name as variation', 'variations.sub_sku',
            'variations.default_sell_price', 'variations.sell_price_inc_tax',
            'pv.name as product_variation', 'u.short_name as unit', 'u.id as unit_id', 'u.allow_decimal',
            'tr.id as tax_id', 'tr.amount as tax_rate', 'vld.qty_available'
        )->orderBy('p.name')->paginate($this->perPage());

        return $this->paginated($page, fn ($v) => [
            'product_id' => $v->product_id,
            'variation_id' => $v->variation_id,
            'name' => $v->type == 'variable' ? $v->name.' - '.$v->product_variation.' - '.$v->variation : $v->name,
            'sku' => $v->sub_sku ?: $v->sku,
            'image_url' => ! empty($v->image) ? asset('uploads/img/'.rawurlencode($v->image)) : null,
            'unit' => $v->unit,
            'allow_decimal' => (bool) $v->allow_decimal,
            'price_inc_tax' => (float) $v->sell_price_inc_tax,
            'price_exc_tax' => (float) $v->default_sell_price,
            'tax_rate' => (float) ($v->tax_rate ?? 0),
            'enable_stock' => (bool) $v->enable_stock,
            'qty_available' => $v->enable_stock ? (float) $v->qty_available : null,
            // the weight on a scale's label; one for any other barcode
            'scanned_quantity' => $scanned,
        ]);
    }

    /**
     * A sale from the app: final, draft or quotation. The app sends lines
     * (variation, quantity, price incl. tax, line discount), an order
     * discount and payments; this builds the portal's POS form from them and
     * hands it to SellPosController::store.
     */
    public function storeSale(Request $request)
    {
        $this->requireAny(['sell.create']);
        $request->validate([
            'location_id' => 'required|integer',
            'contact_id' => 'required|integer',
            'status' => 'required|in:final,draft,quotation',
            'lines' => 'required|array|min:1',
            'lines.*.variation_id' => 'required|integer',
            'lines.*.quantity' => 'required|numeric|gt:0',
            'lines.*.unit_price_inc_tax' => 'required|numeric|min:0',
            'lines.*.discount_type' => 'nullable|in:fixed,percentage',
            'lines.*.discount_amount' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|in:fixed,percentage',
            'discount_amount' => 'nullable|numeric|min:0',
            'shipping_charges' => 'nullable|numeric|min:0',
            'payments' => 'nullable|array',
            'payments.*.method' => 'required|string',
            'payments.*.amount' => 'required|numeric|min:0',
            'payments.*.account_id' => 'nullable|integer',
            'sale_note' => 'nullable|string|max:2000',
            'staff_note' => 'nullable|string|max:2000',
        ]);
        $business_id = $this->businessId();

        $variations = Variation::join('products as p', 'p.id', '=', 'variations.product_id')
            ->where('p.business_id', $business_id)
            ->whereIn('variations.id', collect($request->input('lines'))->pluck('variation_id'))
            ->select('variations.*', 'p.type as product_type', 'p.enable_stock', 'p.unit_id', 'p.tax as tax_id')
            ->get()->keyBy('id');
        $taxes = TaxRate::where('business_id', $business_id)->pluck('amount', 'id');

        $products = [];
        $lines_total = 0;
        foreach (array_values($request->input('lines')) as $i => $line) {
            $v = $variations[$line['variation_id']] ?? null;
            if (empty($v)) {
                throw new \App\Exceptions\CrossBusinessReferenceException();
            }
            $rate = (float) ($taxes[$v->tax_id] ?? 0);
            $inc = (float) $line['unit_price_inc_tax'];
            $exc = $rate ? $inc / (1 + $rate / 100) : $inc;
            $qty = (float) $line['quantity'];
            $d_type = $line['discount_type'] ?? 'fixed';
            $d_amount = (float) ($line['discount_amount'] ?? 0);
            $line_price = $d_type == 'percentage' ? $inc * (1 - $d_amount / 100) : $inc - $d_amount;
            $lines_total += $line_price * $qty;
            // As the POS row sends it: the price and its tax after the line's
            // discount, and a fixed discount as an amount off the price before
            // tax (the app takes it off the price the customer sees).
            $line_exc = $rate ? $line_price / (1 + $rate / 100) : $line_price;
            if ($d_type == 'fixed' && $rate) {
                $d_amount = $d_amount / (1 + $rate / 100);
            }

            $products[$i + 1] = [
                'product_type' => $v->product_type,
                'product_id' => $v->product_id,
                'variation_id' => $v->id,
                'enable_stock' => $v->enable_stock,
                'quantity' => $qty,
                'unit_price' => $exc,
                'unit_price_inc_tax' => $line_price,
                'line_discount_type' => $d_type,
                'line_discount_amount' => $d_amount,
                'item_tax' => $line_price - $line_exc,
                'tax_id' => $v->tax_id,
                'product_unit_id' => $v->unit_id,
                'sub_unit_id' => $v->unit_id,
                'base_unit_multiplier' => 1,
                'sell_line_note' => $line['note'] ?? '',
            ];
        }

        $discount_type = $request->input('discount_type', 'fixed') ?: 'fixed';
        $discount_amount = (float) $request->input('discount_amount', 0);
        $order_discount = $discount_type == 'percentage' ? $lines_total * $discount_amount / 100 : $discount_amount;
        $shipping = (float) $request->input('shipping_charges', 0);
        $final_total = max($lines_total - $order_discount + $shipping, 0);

        $payments = [];
        $paid = 0;
        if ($request->input('status') == 'final') {
            foreach ((array) $request->input('payments', []) as $p) {
                $payments[] = ['amount' => (float) $p['amount'], 'method' => $p['method'], 'account_id' => $p['account_id'] ?? null,
                    'note' => $p['note'] ?? '', 'card_number' => '', 'card_holder_name' => '', 'cheque_number' => '', 'bank_account_number' => ''];
                $paid += (float) $p['amount'];
            }
        }
        $change = max($paid - $final_total, 0);
        $payments['change_return'] = ['method' => 'cash', 'account_id' => null];

        $form = [
            'location_id' => $request->input('location_id'),
            'contact_id' => $request->input('contact_id'),
            'status' => $request->input('status'),
            'is_quotation' => $request->input('status') == 'quotation' ? 1 : 0,
            'products' => $products,
            'price_group' => 0,
            'sell_price_tax' => session('business.sell_price_tax'),
            'discount_type' => $discount_type,
            'discount_amount' => $discount_amount,
            'rp_redeemed' => 0, 'rp_redeemed_amount' => 0,
            'tax_rate_id' => '', 'tax_calculation_amount' => 0,
            'shipping_details' => '', 'shipping_charges' => $shipping,
            'advance_balance' => 0,
            'sale_note' => (string) $request->input('sale_note', ''),
            'staff_note' => (string) $request->input('staff_note', ''),
            'final_total' => $final_total,
            'change_return' => $change,
            'payment' => $payments,
        ];

        // the POS form, posted as the POS screen does
        $outcome = $this->portal($request, '/pos', $form, fn ($sub) => app(SellPosController::class)->store($sub), true);
        if ($outcome['response'] instanceof \Illuminate\Http\RedirectResponse) {
            // no open register: the POS sends the user to open one
            return response()->json(['message' => __('lang_v1.open_register_first')], 409);
        }
        if (! $outcome['success']) {
            return $this->refused($outcome);
        }
        $result = $outcome['response'];

        return response()->json([
            'message' => $result['msg'],
            'data' => ['id' => $result['transaction_id'] ?? null, 'final_total' => $final_total, 'change_return' => $change],
        ]);
    }

    private function registerData(): ?array
    {
        $register = CashRegister::where('business_id', $this->businessId())->where('user_id', auth()->id())
            ->where('status', 'open')->first();
        if (empty($register)) {
            return null;
        }
        $d = $this->cashRegisterUtil->getRegisterDetails($register->id);

        return [
            'id' => $register->id,
            'location_id' => $register->location_id,
            'location_name' => $d->location_name ?? null,
            'open_time' => (string) $register->created_at,
            'cash_in_hand' => (float) $d->cash_in_hand,
            'total_cash' => (float) $d->total_cash,
            'total_card' => (float) $d->total_card,
            'total_cheque' => (float) $d->total_cheque,
            'total_bank_transfer' => (float) $d->total_bank_transfer,
            'total_other' => (float) $d->total_other,
            'total_sale' => (float) $d->total_sale,
            'total_refund' => (float) $d->total_refund,
            'total_cash_refund' => (float) $d->total_cash_refund,
            'total_expense' => (float) ($d->total_expense ?? 0),
            'expected_cash' => (float) $d->cash_in_hand + (float) $d->total_cash - (float) $d->total_cash_refund - (float) ($d->total_cash_expense ?? 0),
        ];
    }
}
