<?php

namespace App\Http\Controllers\Api\V1;

use App\Account;
use App\AccountTransaction;
use App\BusinessLocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Payment accounts for the app: balances, an account's movements, a fund
 * transfer and a deposit (saved by the portal's AccountController). A user
 * kept to some locations sees only those locations' payment accounts, as on
 * the portal's account list.
 */
class AccountController extends ApiController
{
    private function guard(): void
    {
        $this->requireAny(['account.access']);
        if (! in_array('account', (array) session('business.enabled_modules', []))) {
            abort(403, 'Unauthorized action.');
        }
    }

    /** The ids of the accounts the user may see, or null for all of the business's. */
    private function visibleIds(): ?array
    {
        $business_id = $this->businessId();
        $permitted = auth()->user()->permitted_locations();
        if ($permitted == 'all' || auth()->user()->hasRole('Admin#'.$business_id)) {
            return null;
        }
        $ids = [];
        foreach (BusinessLocation::where('business_id', $business_id)->whereIn('id', $permitted)->get() as $location) {
            foreach ((array) json_decode($location->default_payment_accounts ?? '', true) as $account) {
                if (! empty($account['is_enabled']) && ! empty($account['account'])) {
                    $ids[] = (int) $account['account'];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function accounts()
    {
        $query = Account::where('accounts.business_id', $this->businessId());
        if (($ids = $this->visibleIds()) !== null) {
            $query->whereIn('accounts.id', $ids);
        }

        return $query;
    }

    public function index(Request $request)
    {
        $this->guard();
        $rows = $this->accounts()
            ->leftJoin('account_transactions as at', fn ($j) => $j->on('at.account_id', '=', 'accounts.id')->whereNull('at.deleted_at'))
            ->leftJoin('account_types as ats', 'ats.id', '=', 'accounts.account_type_id')
            ->where('accounts.is_closed', $request->input('status') == 'closed' ? 1 : 0)
            ->groupBy('accounts.id', 'accounts.name', 'accounts.account_number', 'ats.name', 'accounts.is_closed')
            ->orderBy('accounts.name')
            ->get(['accounts.id', 'accounts.name', 'accounts.account_number', 'ats.name as account_type', 'accounts.is_closed',
                DB::raw("COALESCE(SUM(IF(at.type='credit', at.amount, -1 * at.amount)), 0) as balance")]);

        return response()->json([
            'data' => $rows->map(fn ($a) => [
                'id' => $a->id, 'name' => $a->name, 'account_number' => $a->account_number, 'account_type' => $a->account_type,
                'is_closed' => (bool) $a->is_closed, 'balance' => (float) $a->balance,
            ])->values(),
            'total' => (float) $rows->sum('balance'),
        ]);
    }

    /** An account's movements, newest first, each with the balance after it. */
    public function show(Request $request, $id)
    {
        $this->guard();
        $account = $this->accounts()->findOrFail($id);
        $balance = (float) AccountTransaction::where('account_id', $account->id)->whereNull('deleted_at')
            ->sum(DB::raw("IF(type='credit', amount, -1 * amount)"));

        $page = AccountTransaction::where('account_transactions.account_id', $account->id)->whereNull('account_transactions.deleted_at')
            ->leftJoin('transactions as t', 't.id', '=', 'account_transactions.transaction_id')
            ->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')
            // the other side of a transfer points at this row, or this row at it
            ->leftJoin('account_transactions as tt', fn ($j) => $j->where(fn ($w) => $w->whereColumn('tt.id', 'account_transactions.transfer_transaction_id')
                ->orWhereColumn('tt.transfer_transaction_id', 'account_transactions.id'))->whereColumn('tt.account_id', '!=', 'account_transactions.account_id'))
            ->leftJoin('accounts as other', 'other.id', '=', 'tt.account_id')
            ->orderByDesc('account_transactions.operation_date')->orderByDesc('account_transactions.id')
            ->select('account_transactions.*', 't.type as transaction_type', 't.invoice_no', 't.ref_no', 'c.name as contact_name',
                'c.supplier_business_name', 'other.name as other_account')
            ->paginate($this->perPage());

        // the balance after each row: the current balance less everything newer
        $newer = 0.0;
        if ($page->currentPage() > 1) {
            $first = $page->items()[0] ?? null;
            if ($first) {
                $newer = (float) AccountTransaction::where('account_id', $account->id)->whereNull('deleted_at')
                    ->where(fn ($w) => $w->where('operation_date', '>', $first->operation_date)
                        ->orWhere(fn ($x) => $x->where('operation_date', $first->operation_date)->where('id', '>', $first->id)))
                    ->sum(DB::raw("IF(type='credit', amount, -1 * amount)"));
            }
        }
        $running = $balance - $newer;
        $rows = [];
        foreach ($page->items() as $r) {
            $signed = $r->type == 'credit' ? (float) $r->amount : -(float) $r->amount;
            $rows[] = [
                'id' => $r->id,
                'operation_date' => (string) $r->operation_date,
                'type' => $r->type,
                'amount' => (float) $r->amount,
                'balance' => round($running, 4),
                'description' => $this->describe($r),
                'reference' => $r->invoice_no ?: $r->ref_no,
                'contact' => $r->supplier_business_name ?: $r->contact_name,
                'note' => $r->note,
            ];
            $running -= $signed;
        }

        return response()->json([
            'data' => $rows,
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            'account' => ['id' => $account->id, 'name' => $account->name, 'account_number' => $account->account_number, 'balance' => $balance,
                'is_closed' => (bool) $account->is_closed],
        ]);
    }

    private function describe($r): string
    {
        if ($r->sub_type == 'fund_transfer') {
            return __('account.fund_transfer').($r->other_account ? ' ('.($r->type == 'credit' ? __('lang_v1.from') : __('lang_v1.to')).' '.$r->other_account.')' : '');
        }
        if ($r->sub_type == 'deposit') {
            return __('account.deposit');
        }
        if ($r->sub_type == 'opening_balance') {
            return __('account.opening_balance');
        }
        if ($r->transaction_type) {
            $key = 'lang_v1.'.$r->transaction_type;

            return trans()->has($key) ? __($key) : ucfirst(str_replace('_', ' ', $r->transaction_type));
        }

        return __('account.payment_for');
    }

    public function transfer(Request $request)
    {
        $this->guard();
        $request->validate(['from_account' => 'required|integer', 'to_account' => 'required|integer|different:from_account',
            'amount' => 'required|numeric|gt:0', 'note' => 'nullable|string|max:1000']);
        $this->accounts()->findOrFail($request->input('from_account'));
        $this->accounts()->findOrFail($request->input('to_account'));

        $result = $this->portal($request, '/account/fund-transfer', [
            'from_account' => $request->input('from_account'), 'to_account' => $request->input('to_account'),
            'amount' => $request->input('amount'), 'note' => (string) $request->input('note', ''), 'operation_date' => $this->formDate(),
        ], fn ($sub) => app(\App\Http\Controllers\AccountController::class)->postFundTransfer($sub));

        return $result['success'] ? $this->index(new Request()) : $this->refused($result);
    }

    public function deposit(Request $request)
    {
        $this->guard();
        $request->validate(['account_id' => 'required|integer', 'from_account' => 'nullable|integer|different:account_id',
            'amount' => 'required|numeric|gt:0', 'note' => 'nullable|string|max:1000']);
        $this->accounts()->findOrFail($request->input('account_id'));
        if ($request->filled('from_account')) {
            $this->accounts()->findOrFail($request->input('from_account'));
        }

        $result = $this->portal($request, '/account/deposit', [
            'account_id' => $request->input('account_id'), 'from_account' => $request->input('from_account'),
            'amount' => $request->input('amount'), 'note' => (string) $request->input('note', ''), 'operation_date' => $this->formDate(),
        ], fn ($sub) => app(\App\Http\Controllers\AccountController::class)->postDeposit($sub));

        return $result['success'] ? $this->index(new Request()) : $this->refused($result);
    }
}
