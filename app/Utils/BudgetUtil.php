<?php

namespace App\Utils;

use App\Budget;
use App\BudgetLine;
use App\ChartOfAccount;
use DB;

class BudgetUtil extends Util
{
    protected $journalUtil;

    public function __construct(JournalUtil $journalUtil)
    {
        $this->journalUtil = $journalUtil;
    }

    /**
     * The form's values, checked: a name, a four-digit fiscal year, months
     * 1-12 and amounts that aren't negative. Messages go to the user.
     *
     * @throws \InvalidArgumentException
     */
    protected function validateBudget(array $input)
    {
        if (trim($input['name'] ?? '') === '') {
            throw new \InvalidArgumentException(__('budget.error_name_required'));
        }
        $year = $input['fiscal_year'] ?? null;
        if (filter_var($year, FILTER_VALIDATE_INT) === false || $year < 2000 || $year > 2100) {
            throw new \InvalidArgumentException(__('budget.error_fiscal_year'));
        }
        foreach ($input['lines'] ?? [] as $line) {
            $month = $line['period_month'] ?? null;
            if (filter_var($month, FILTER_VALIDATE_INT) === false || $month < 1 || $month > 12) {
                throw new \InvalidArgumentException(__('budget.error_period_month'));
            }
            if (! is_numeric($line['budgeted_amount'] ?? 0) || ($line['budgeted_amount'] ?? 0) < 0) {
                throw new \InvalidArgumentException(__('budget.error_budgeted_amount'));
            }
        }
    }

    public function createBudget(array $input, $business_id, $user_id)
    {
        $this->validateBudget($input);
        $this->assertLinesBelongToBusiness($input['lines'] ?? [], $business_id);

        DB::beginTransaction();
        try {
            $budget = Budget::create([
                'business_id' => $business_id,
                'name' => $input['name'],
                'fiscal_year' => $input['fiscal_year'],
                'is_active' => 1,
                'created_by' => $user_id,
            ]);

            $this->saveLines($budget, $input['lines'] ?? []);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $budget->fresh('lines');
    }

    public function updateBudget($budget_id, array $input, $business_id)
    {
        DB::beginTransaction();
        try {
            $budget = Budget::where('business_id', $business_id)->findOrFail($budget_id);
            $this->validateBudget($input);
            $this->assertLinesBelongToBusiness($input['lines'] ?? [], $business_id);
            $budget->name = $input['name'];
            $budget->fiscal_year = $input['fiscal_year'];
            $budget->is_active = ! empty($input['is_active']) ? 1 : 0;
            $budget->save();

            $budget->lines()->delete();
            $this->saveLines($budget, $input['lines'] ?? []);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $budget->fresh('lines');
    }

    protected function assertLinesBelongToBusiness(array $lines, $business_id)
    {
        $this->assertBelongsToBusiness($business_id, [
            'chart_of_accounts' => array_column($lines, 'chart_of_account_id'),
            'hr_departments' => array_column($lines, 'department_id'),
        ]);
    }

    protected function saveLines(Budget $budget, array $lines)
    {
        foreach ($lines as $line) {
            if (empty($line['chart_of_account_id']) || empty($line['period_month'])) {
                continue;
            }

            BudgetLine::create([
                'budget_id' => $budget->id,
                'chart_of_account_id' => $line['chart_of_account_id'],
                'department_id' => $line['department_id'] ?? null,
                'period_month' => $line['period_month'],
                'budgeted_amount' => $line['budgeted_amount'] ?? 0,
            ]);
        }
    }

    /**
     * For each budget line, compares the budgeted amount against the actual
     * posted to the GL for that account within that calendar month of the
     * budget's fiscal year — reusing JournalUtil::getGeneralLedgerForAccount()
     * rather than a separate aggregate query. Returns an empty "actual" of 0
     * for any line where the business hasn't posted anything yet (e.g. GL not
     * enabled, or that account genuinely has no activity that month).
     */
    public function getBudgetVsActual($budget_id, $business_id)
    {
        $budget = Budget::where('business_id', $business_id)->with('lines.chart_of_account', 'lines.department')->findOrFail($budget_id);

        // what the ledger holds for the budget's accounts, per month of its fiscal year
        $actuals = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.business_id', $business_id)
            ->whereNull('je.deleted_at')
            ->where('je.is_posted', 1)
            ->whereIn('jl.chart_of_account_id', $budget->lines->pluck('chart_of_account_id')->unique()->all() ?: [0])
            ->whereBetween('je.entry_date', [$budget->fiscal_year.'-01-01', $budget->fiscal_year.'-12-31'])
            ->groupBy('jl.chart_of_account_id', DB::raw('MONTH(je.entry_date)'))
            ->selectRaw('jl.chart_of_account_id, MONTH(je.entry_date) as month, SUM(jl.debit) as debit, SUM(jl.credit) as credit')
            ->get()
            ->keyBy(function ($row) {
                return $row->chart_of_account_id.'-'.$row->month;
            });

        $rows = [];

        foreach ($budget->lines as $line) {
            $totals = $actuals[$line->chart_of_account_id.'-'.(int) $line->period_month] ?? null;
            $total_debit = (float) ($totals->debit ?? 0);
            $total_credit = (float) ($totals->credit ?? 0);

            $account = $line->chart_of_account;
            $is_debit_normal = ! empty($account) && $account->isDebitNormal();
            $actual = $is_debit_normal ? ($total_debit - $total_credit) : ($total_credit - $total_debit);

            $rows[] = [
                'line' => $line,
                'account_name' => $account->name ?? '',
                'department' => $line->department->name ?? null,
                'period_month' => $line->period_month,
                'budgeted_amount' => $line->budgeted_amount,
                'actual_amount' => $actual,
                'variance' => $actual - $line->budgeted_amount,
            ];
        }

        return $rows;
    }
}
