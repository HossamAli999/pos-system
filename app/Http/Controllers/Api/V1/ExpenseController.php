<?php

namespace App\Http\Controllers\Api\V1;

use App\Transaction;
use Illuminate\Http\Request;

/** Expenses for the mobile app; saving goes through the portal's expense form. */
class ExpenseController extends ApiController
{
    public function index(Request $request)
    {
        $this->requireAny(['all_expense.access', 'view_own_expense']);
        $query = Transaction::where('transactions.business_id', $this->businessId())
            ->whereIn('transactions.type', ['expense', 'expense_refund'])
            ->with(['location:id,name', 'payment_lines'])
            ->leftJoin('expense_categories as ec', 'ec.id', '=', 'transactions.expense_category_id')
            ->select('transactions.*', 'ec.name as category_name')
            ->orderByDesc('transactions.transaction_date');
        $permitted = auth()->user()->permitted_locations();
        if ($permitted != 'all') {
            $query->whereIn('transactions.location_id', $permitted);
        }
        if (! auth()->user()->can('all_expense.access')) {
            $query->where(fn ($w) => $w->where('transactions.created_by', auth()->id())->orWhere('transactions.expense_for', auth()->id()));
        }
        foreach (['location_id', 'expense_category_id', 'payment_status'] as $f) {
            if ($request->filled($f)) {
                $query->where('transactions.'.$f, $request->input($f));
            }
        }
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($w) => $w->where('transactions.ref_no', 'like', "%{$q}%")->orWhere('transactions.additional_notes', 'like', "%{$q}%"));
        }

        return $this->paginated($query->paginate($this->perPage()), function ($t) {
            $paid = (float) $t->payment_lines->sum('amount');

            return [
                'id' => $t->id,
                'type' => $t->type,
                'ref_no' => $t->ref_no,
                'transaction_date' => (string) $t->transaction_date,
                'category' => $t->category_name,
                'location' => $t->location->name ?? null,
                'payment_status' => $t->payment_status,
                'final_total' => (float) $t->final_total,
                'total_paid' => $paid,
                'additional_notes' => $t->additional_notes,
            ];
        });
    }

    public function store(Request $request)
    {
        $this->requireAny(['expense.add']);
        $request->validate([
            'location_id' => 'required|integer',
            'final_total' => 'required|numeric|gt:0',
            'expense_category_id' => 'nullable|integer',
            'additional_notes' => 'nullable|string|max:2000',
            'is_refund' => 'nullable|boolean',
            'payment' => 'nullable|array',
            'payment.amount' => 'nullable|numeric|min:0',
            'payment.method' => 'nullable|string',
            'payment.account_id' => 'nullable|integer',
        ]);
        $this->assertLocation($request->input('location_id'));
        $pay = (array) $request->input('payment', []);
        $form = [
            'location_id' => $request->input('location_id'), 'ref_no' => '', 'transaction_date' => $this->formDate(),
            'final_total' => $request->input('final_total'),
            'expense_category_id' => $request->input('expense_category_id'),
            'additional_notes' => (string) $request->input('additional_notes', ''),
            'is_refund' => $request->boolean('is_refund') ? 1 : 0,
            'payment' => [['amount' => $pay['amount'] ?? $request->input('final_total'), 'method' => $pay['method'] ?? 'cash',
                'account_id' => $pay['account_id'] ?? null, 'paid_on' => $this->formDate(), 'note' => '']],
        ];

        $before = (int) Transaction::max('id');
        $result = $this->portal($request, '/expenses', $form, fn ($sub) => app(\App\Http\Controllers\ExpenseController::class)->store($sub));
        $id = Transaction::where('business_id', $this->businessId())->whereIn('type', ['expense', 'expense_refund'])
            ->where('created_by', auth()->id())->where('id', '>', $before)->max('id');
        if (! $result['success'] || empty($id)) {
            return $this->refused($result);
        }

        return response()->json(['message' => $result['msg'], 'data' => ['id' => $id]], 201);
    }
}
