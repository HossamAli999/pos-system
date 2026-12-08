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

    public function createBudget(array $input, $business_id, $user_id)
    {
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
        $budget = Budget::where('business_id', $business_id)->with('lines.chart_of_account')->findOrFail($budget_id);

        $rows = [];

        foreach ($budget->lines as $line) {
            $start_date = \Carbon::createFromDate($budget->fiscal_year, $line->period_month, 1)->startOfMonth()->toDateString();
            $end_date = \Carbon::createFromDate($budget->fiscal_year, $line->period_month, 1)->endOfMonth()->toDateString();

            $ledger_lines = $this->journalUtil->getGeneralLedgerForAccount($business_id, $line->chart_of_account_id, $start_date, $end_date);

            $total_debit = $ledger_lines->sum('debit');
            $total_credit = $ledger_lines->sum('credit');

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
