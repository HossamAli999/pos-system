<?php

namespace App\Http\Controllers\Accounting;

use App\BusinessLocation;
use App\ChartOfAccount;
use App\Http\Controllers\Controller;
use App\Utils\JournalUtil;

class GlReportController extends Controller
{
    protected $journalUtil;

    public function __construct(JournalUtil $journalUtil)
    {
        $this->journalUtil = $journalUtil;
    }

    /**
     * Trial balance — mirrors the layout of the existing (legacy)
     * account_reports/trial_balance.blade.php for familiarity, but is computed
     * entirely from journal_lines rather than the cash ledger.
     */
    public function trialBalance()
    {
        if (! auth()->user()->can('gl.view_reports')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $end_date = request()->input('end_date', \Carbon::now()->toDateString());

        $location = $this->reportLocations($business_id);
        $rows = $this->journalUtil->getTrialBalance($business_id, $end_date, $location['ids']);

        $total_debit = $rows->sum('total_debit');
        $total_credit = $rows->sum('total_credit');

        return view('accounting.reports.trial_balance')->with(array_merge(compact('rows', 'total_debit', 'total_credit', 'end_date'), $location['view']));
    }

    /**
     * Balance sheet as of a given date.
     */
    public function balanceSheet()
    {
        if (! auth()->user()->can('gl.view_reports')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $as_of_date = request()->input('as_of_date', \Carbon::now()->toDateString());

        $location = $this->reportLocations($business_id);
        $data = $this->journalUtil->getBalanceSheet($business_id, $as_of_date, $location['ids']);

        return view('accounting.reports.balance_sheet')->with(array_merge($data, ['as_of_date' => $as_of_date], $location['view']));
    }

    /**
     * Profit & loss for a date range.
     */
    public function profitAndLoss()
    {
        if (! auth()->user()->can('gl.view_reports')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $start_date = request()->input('start_date', \Carbon::now()->startOfMonth()->toDateString());
        $end_date = request()->input('end_date', \Carbon::now()->toDateString());

        $location = $this->reportLocations($business_id);
        $data = $this->journalUtil->getProfitAndLoss($business_id, $start_date, $end_date, $location['ids']);

        return view('accounting.reports.profit_and_loss')->with(array_merge($data, ['start_date' => $start_date, 'end_date' => $end_date], $location['view']));
    }

    /**
     * General ledger detail for a single account.
     */
    public function generalLedger()
    {
        if (! auth()->user()->can('gl.view_reports')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $accounts = ChartOfAccount::forDropdown($business_id);

        $chart_of_account_id = request()->input('chart_of_account_id');
        $start_date = request()->input('start_date', \Carbon::now()->startOfMonth()->toDateString());
        $end_date = request()->input('end_date', \Carbon::now()->toDateString());

        $location = $this->reportLocations($business_id);
        $lines = collect();
        $running_balance = 0;
        $account = null;

        if (! empty($chart_of_account_id)) {
            $account = ChartOfAccount::where('business_id', $business_id)->find($chart_of_account_id);
            $raw_lines = $this->journalUtil->getGeneralLedgerForAccount($business_id, $chart_of_account_id, $start_date, $end_date, $location['ids']);

            $is_debit_normal = ! empty($account) && $account->isDebitNormal();

            $lines = $raw_lines->map(function ($line) use (&$running_balance, $is_debit_normal) {
                $running_balance += $is_debit_normal ? ($line->debit - $line->credit) : ($line->credit - $line->debit);
                $line->running_balance = $running_balance;

                return $line;
            });
        }

        return view('accounting.reports.general_ledger')->with(array_merge(compact('accounts', 'lines', 'account', 'chart_of_account_id', 'start_date', 'end_date'), $location['view']));
    }

    /**
     * The locations a ledger report covers: the one chosen in the filter,
     * else every location for a user who may use them all (the whole
     * business, business-wide entries included), else the user's own.
     */
    private function reportLocations($business_id): array
    {
        $permitted = auth()->user()->permitted_locations($business_id);
        $location_id = request()->input('location_id');

        if (! empty($location_id)) {
            if (! \App\User::can_access_this_location($location_id, $business_id)) {
                abort(403, __('lang_v1.error_location_not_permitted'));
            }
            $ids = [(int) $location_id];
        } else {
            $ids = $permitted === 'all' ? null : array_map('intval', $permitted);
        }

        return ['ids' => $ids, 'view' => [
            'business_locations' => BusinessLocation::forDropdown($business_id, true),
            'location_id' => $location_id,
            'by_location' => $ids !== null,
        ]];
    }
}
