<?php

namespace App\Api\Records;

use App\Account;
use App\AccountType;
use App\BankStatementImport;
use App\BankStatementLine;
use App\Budget;
use App\ChartOfAccount;
use App\Currency;
use App\CurrencyExchangeRate;
use App\HrDepartment;
use App\Http\Controllers\Accounting\BudgetController;
use App\Http\Controllers\Accounting\ChartOfAccountController;
use App\Http\Controllers\Accounting\JournalEntryController;
use App\Http\Controllers\AccountTypeController;
use App\Http\Controllers\BankReconciliationController;
use App\Http\Controllers\CurrencyExchangeRateController;
use App\JournalEntry;
use App\JournalLine;
use App\Utils\BankReconciliationUtil;
use App\Utils\BudgetUtil;

/** The ledger, budgets, bank statements and exchange rates. */
class Books extends Area
{
    public function modules(): array
    {
        return [
            'journal-entries' => $this->entries(),
            'chart-of-accounts' => $this->chart(),
            'budgets' => $this->budgets(),
            'bank-imports' => $this->bank(),
            'currency-rates' => $this->rates(),
            'account-types' => $this->accountTypes(),
        ];
    }

    private function accounts()
    {
        return ChartOfAccount::forDropdown($this->b());
    }

    private function entries(): array
    {
        $types = ['manual', 'sell', 'purchase', 'payment', 'expense', 'payroll', 'stock_adjustment', 'opening_balance', 'fixed_asset', 'depreciation', 'fx_revaluation', 'sell_return', 'purchase_return'];

        return [
            'title' => __('gl.journal_entries'), 'add_title' => __('gl.add_journal_entry'), 'icon' => 'journal', 'path' => '/accounting/journal-entries', 'create_path' => '/accounting/journal-entries/create',
            'view' => 'journal_entry.view', 'create' => 'journal_entry.create', 'ajax' => false,
            'query' => fn () => $this->here(JournalEntry::where('business_id', $this->b()), 'location_id', true)->withSum('lines as total', 'debit')->orderByDesc('entry_date')->orderByDesc('id'),
            'search' => ['reference_number', 'narration'], 'date' => 'entry_date',
            'filters' => fn () => [$this->select('entry_type', __('gl.entry_type'), collect($types)->mapWithKeys(fn ($t) => [$t => __('gl.type_'.$t)]), ['column' => 'entry_type'])],
            'row' => fn ($e) => ['title' => $e->narration ?: ($e->reference_number ?: '#'.$e->id), 'date' => $e->entry_date->toDateString(), 'subtitle' => $e->narration ? $e->reference_number : null, 'amount' => (float) $e->total,
                'status' => $this->status($e->entry_type, __('gl.type_'.$e->entry_type), $e->entry_type == 'manual' ? 'info' : 'muted')],
            'detail' => function ($e) {
                $by = JournalEntry::where('reversal_of_id', $e->id)->value('id');

                return [
                    self::facts(null, [[__('gl.reference_number'), $e->reference_number], [__('purchase.business_location'), $e->location->name ?? __('gl.business_wide')], [__('lang_v1.added_by'), $e->created_by_user->user_full_name ?? null]]),
                    $this->table(__('gl.entry_lines'), $e->lines()->with('chart_of_account')->get()->map(fn ($l) => ['title' => trim(($l->chart_of_account->code ?? '').' '.($l->chart_of_account->name ?? '')),
                        'subtitle' => implode(' · ', array_filter([(float) $l->debit ? __('gl.debit') : __('gl.credit'), $l->memo])), 'value' => (float) $l->debit ?: (float) $l->credit])),
                    $by || $e->reversal_of_id ? $this->table(' ', array_filter([
                        $by ? ['title' => __('gl.reversed_by_entry').' #'.$by, 'route' => '/records/journal-entries/'.$by] : null,
                        $e->reversal_of_id ? ['title' => __('gl.reverses_entry').' #'.$e->reversal_of_id, 'route' => '/records/journal-entries/'.$e->reversal_of_id] : null,
                    ])) : null,
                ];
            },
            'fields' => fn () => [
                $this->date('entry_date', __('gl.entry_date'), ['required' => true, 'default' => now()]), $this->location(['required' => auth()->user()->permitted_locations() != 'all', 'default' => null, 'help' => __('gl.entry_location_help')]),
                $this->text('narration', __('gl.narration')),
                $this->field('lines', 'lines', __('gl.entry_lines'), ['required' => true, 'columns' => [
                    $this->select('chart_of_account_id', __('gl.account'), $this->accounts(), ['required' => true]),
                    $this->number('debit', __('gl.debit'), ['as' => 'money']), $this->number('credit', __('gl.credit'), ['as' => 'money']), $this->text('memo', __('brand.note')),
                ]]),
            ],
            'store' => [JournalEntryController::class, 'store'],
            'actions' => fn ($e) => [$this->can('journal_entry.create') && ! $e->reversal_of_id && ! JournalEntry::where('reversal_of_id', $e->id)->exists() ? [
                'key' => 'reverse', 'label' => __('gl.reverse_entry'), 'icon' => 'return', 'confirm' => __('gl.confirm_reverse_entry'), 'call' => fn ($request) => app(JournalEntryController::class)->reverse($request, $e->id),
            ] : null],
        ];
    }

    private function chart(): array
    {
        $categories = collect(['asset', 'liability', 'equity', 'income', 'expense'])->mapWithKeys(fn ($c) => [$c => __('gl.category_'.$c)]);

        return [
            'title' => __('gl.chart_of_accounts'), 'add_title' => __('gl.add_account'), 'icon' => 'account', 'path' => '/accounting/chart-of-accounts', 'create_path' => '/accounting/chart-of-accounts/create',
            'view' => 'gl.manage', 'create' => 'gl.manage', 'edit' => 'gl.manage', 'delete' => 'gl.manage', 'delete_if' => fn ($a) => ! JournalLine::where('chart_of_account_id', $a->id)->exists(), 'ajax' => false,
            'query' => fn () => ChartOfAccount::where('business_id', $this->b())->with('parent')->orderBy('code')->orderBy('name'), 'search' => ['code', 'name'],
            'filters' => fn () => [$this->select('account_category', __('gl.account_category'), $categories, ['column' => 'account_category'])],
            'row' => fn ($a) => ['title' => trim($a->code.' '.$a->name), 'subtitle' => implode(' · ', array_filter([$categories[$a->account_category] ?? null, $a->parent->name ?? null])), 'status' => $a->is_active ? null : $this->active(false)],
            'fields' => fn ($a) => [
                $this->text('code', __('gl.code')), $this->name(__('gl.name')), $this->select('account_category', __('gl.account_category'), $categories, ['required' => true]), $this->text('account_subcategory', __('gl.account_subcategory')),
                $this->select('parent_id', __('gl.parent_account'), $this->accounts()->except($a ? [$a->id] : [])),
                $this->select('linked_account_id', __('gl.linked_account'), $this->names(Account::class), ['help' => __('gl.linked_account_help')]),
                $this->number('opening_balance', __('gl.opening_balance'), ['default' => 0, 'min' => -1000000000000]), $this->date('opening_balance_date', __('gl.opening_balance_date')), $this->yesNo('is_active', __('gl.is_active'), ['default' => true]),
            ],
            'form' => fn ($v) => $v + ['is_active' => 0],
            'store' => [ChartOfAccountController::class, 'store'], 'update' => [ChartOfAccountController::class, 'update'], 'destroy' => [ChartOfAccountController::class, 'destroy'],
        ];
    }

    private function budgets(): array
    {
        $months = fn () => collect(range(1, 12))->mapWithKeys(fn ($m) => [$m => __('budget.month_'.$m)]);

        return [
            'title' => __('budget.budgets'), 'add_title' => __('budget.add_budget'), 'icon' => 'budget', 'path' => '/budgets', 'create_path' => '/budgets/create',
            'view' => 'budget.view', 'create' => 'budget.manage', 'edit' => 'budget.manage', 'delete' => 'budget.manage', 'ajax' => false,
            'query' => fn () => Budget::where('business_id', $this->b())->withSum('lines as total', 'budgeted_amount')->orderByDesc('fiscal_year')->orderBy('name'), 'search' => ['name', 'fiscal_year'],
            'row' => fn ($b) => ['title' => $b->name, 'subtitle' => (string) $b->fiscal_year, 'amount' => (float) $b->total, 'status' => $this->active($b->is_active)],
            'detail' => fn ($b) => [$this->table(__('budget.lines'), collect(app(BudgetUtil::class)->getBudgetVsActual($b->id, $this->b()))->map(fn ($l) => [
                'title' => $l['account_name'].' · '.__('budget.month_'.(int) $l['period_month']), 'value' => (float) $l['actual_amount'],
                'subtitle' => implode(' · ', array_filter([$l['department'], __('budget.budgeted_amount').': '.$this->qty($l['budgeted_amount']), __('budget.variance').': '.$this->qty($l['variance'])])),
            ]))],
            'fields' => fn ($b) => [
                $this->name(__('budget.name')), $this->number('fiscal_year', __('budget.fiscal_year'), ['required' => true, 'default' => (int) now()->year]), $b ? $this->yesNo('is_active', __('budget.is_active')) : null,
                $this->field('lines', 'lines', __('budget.lines'), ['required' => true, 'columns' => [
                    $this->select('chart_of_account_id', __('budget.account'), $this->accounts(), ['required' => true]), $this->select('period_month', __('budget.period_month'), $months(), ['required' => true, 'value' => (int) now()->month]),
                    $this->select('department_id', __('budget.department'), $this->names(HrDepartment::class)), $this->number('budgeted_amount', __('budget.budgeted_amount'), ['required' => true, 'as' => 'money']),
                ], 'value' => $b ? $b->lines->map(fn ($l) => ['line_id' => $l->id, 'chart_of_account_id' => $l->chart_of_account_id, 'period_month' => (int) $l->period_month, 'department_id' => $l->department_id, 'budgeted_amount' => (float) $l->budgeted_amount])->all() : []]),
            ],
            'form' => fn ($v) => ['fiscal_year' => (int) $v['fiscal_year']] + $v,
            'store' => [BudgetController::class, 'store'], 'update' => [BudgetController::class, 'update'], 'destroy' => [BudgetController::class, 'destroy'],
        ];
    }

    private function bank(): array
    {
        $describe = fn ($l) => implode(' · ', array_filter([$this->api->day($l->transaction_date), $l->description, $this->qty((float) $l->debit ?: (float) $l->credit)]));

        return [
            'title' => __('bank_reconciliation.bank_reconciliation'), 'icon' => 'account', 'path' => '/bank-reconciliation/imports', 'view' => 'bank_reconciliation.view',
            'query' => fn () => BankStatementImport::where('business_id', $this->b())->with('account')->orderByDesc('id'), 'search' => ['original_filename'],
            'row' => fn ($i) => ['title' => $i->account->name ?? '', 'subtitle' => $i->original_filename, 'date' => $i->created_at->format('Y-m-d H:i'), 'tag' => $i->matched_lines.' / '.$i->total_lines],
            'detail' => fn ($i) => [$this->table(__('bank_reconciliation.total_lines'), $i->lines->map(fn ($l) => ['title' => $l->description ?: $l->reference_number, 'subtitle' => implode(' · ', array_filter([$this->api->day($l->transaction_date), $l->reference_number])),
                'value' => (float) $l->credit - (float) $l->debit, 'status' => $this->status($l->match_status, __('bank_reconciliation.'.$l->match_status), ['unmatched' => 'warning', 'ignored' => 'muted'][$l->match_status] ?? 'success')]))],
            'actions' => function ($i) use ($describe) {
                $open = $i->lines->where('match_status', 'unmatched');
                if ($open->isEmpty() || ! $this->can('bank_reconciliation.manage')) {
                    return [];
                }
                $line = fn () => $this->select('line_id', __('bank_reconciliation.description'), $open->mapWithKeys(fn ($l) => [$l->id => $describe($l)]), ['required' => true]);
                $entries = app(BankReconciliationUtil::class)->getUnmatchedAccountTransactions($i->account_id)
                    ->mapWithKeys(fn ($t) => [$t->id => implode(' · ', array_filter([$this->api->day($t->operation_date), __('account.'.$t->type), $this->qty($t->amount), $t->note]))]);
                // only the lines of this import, whatever id was sent
                $own = fn ($request) => BankStatementLine::where('bank_statement_import_id', $i->id)->findOrFail($request->input('line_id'))->id;

                return [
                    ['key' => 'auto', 'label' => __('bank_reconciliation.auto_match'), 'icon' => 'done', 'style' => 'primary', 'call' => fn () => app(BankReconciliationController::class)->autoMatch($i->id)],
                    $entries->isEmpty() ? null : ['key' => 'match', 'label' => __('bank_reconciliation.manual_match'), 'icon' => 'approve',
                        'fields' => [$line(), $this->select('account_transaction_id', __('bank_reconciliation.matched_transaction'), $entries, ['required' => true])],
                        'call' => fn ($request) => app(BankReconciliationController::class)->manualMatch($request, $own($request))],
                    ['key' => 'ignore', 'label' => __('bank_reconciliation.ignore'), 'icon' => 'reject', 'fields' => [$line()], 'call' => fn ($request) => app(BankReconciliationController::class)->ignoreLine($own($request))],
                ];
            },
        ];
    }

    private function rates(): array
    {
        $base = fn () => Currency::find(session('business.currency_id'));

        return [
            'title' => __('currency.exchange_rates'), 'add_title' => __('currency.add_rate'), 'icon' => 'currency', 'path' => '/currency-rates', 'needs' => 'account',
            'view' => 'currency_rate.manage', 'create' => 'currency_rate.manage', 'delete' => 'currency_rate.manage', 'has_detail' => true,
            'query' => fn () => CurrencyExchangeRate::where('currency_exchange_rates.business_id', $this->b())->join('currencies as c', 'c.id', '=', 'currency_exchange_rates.currency_id')
                ->select('currency_exchange_rates.*', 'c.currency as currency_name', 'c.code as currency_code')->orderByDesc('effective_date')->orderByDesc('currency_exchange_rates.id'),
            'search' => ['c.currency', 'c.code'],
            'row' => fn ($r) => ['title' => $r->currency_name.' ('.$r->currency_code.')', 'date' => substr((string) $r->effective_date, 0, 10), 'tag' => (string) (float) $r->rate],
            'detail' => fn ($r) => [self::facts(null, [['1 '.$r->currency_code, (float) $r->rate.' '.($base()->code ?? '')], [__('currency.effective_date'), $r->effective_date, 'date']])],
            'fields' => fn () => [
                $this->select('currency_id', __('currency.currency'), Currency::where('id', '!=', session('business.currency_id'))->orderBy('country')->get()->mapWithKeys(fn ($c) => [$c->id => $c->country.' - '.$c->currency.' ('.$c->code.')']), ['required' => true]),
                $this->number('rate', __('currency.rate'), ['required' => true, 'min' => 0.000001, 'help' => __('currency.rate_help', ['base' => $base()->code ?? ''])]), $this->date('effective_date', __('currency.effective_date'), ['required' => true, 'default' => now()]),
            ],
            'store' => [CurrencyExchangeRateController::class, 'store'], 'destroy' => [CurrencyExchangeRateController::class, 'destroy'],
        ];
    }

    private function accountTypes(): array
    {
        return [
            'title' => __('lang_v1.account_types'), 'add_title' => __('lang_v1.add_account_type'), 'icon' => 'category', 'path' => '/account-types', 'needs' => 'account',
            'view' => 'account.access', 'create' => 'account.access', 'edit' => 'account.access', 'delete' => 'account.access', 'ajax' => false,
            'query' => fn () => AccountType::where('account_types.business_id', $this->b())->leftJoin('account_types as p', 'p.id', '=', 'account_types.parent_account_type_id')
                ->select('account_types.*', 'p.name as parent_name')->orderByRaw('COALESCE(p.name, account_types.name), p.name IS NOT NULL, account_types.name'),
            'search' => ['account_types.name'],
            'row' => fn ($t) => ['title' => $t->name, 'subtitle' => $t->parent_name],
            'fields' => fn ($t) => [$this->name(__('lang_v1.name')), $this->select('parent_account_type_id', __('lang_v1.parent_account_type'),
                $this->names(AccountType::class, 'name', fn ($q) => $q->whereNull('parent_account_type_id')->when($t, fn ($x) => $x->where('id', '!=', $t->id))))],
            'store' => [AccountTypeController::class, 'store'], 'update' => [AccountTypeController::class, 'update'], 'destroy' => [AccountTypeController::class, 'destroy'],
        ];
    }
}
