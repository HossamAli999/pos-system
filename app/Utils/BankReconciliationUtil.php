<?php

namespace App\Utils;

use App\AccountTransaction;
use App\BankStatementImport;
use App\BankStatementLine;
use DB;
use Excel;

class BankReconciliationUtil extends Util
{
    public function importCsv($file, $account_id, $business_id, $user_id)
    {
        $this->assertBelongsToBusiness($business_id, ['accounts' => $account_id]);

        $parsed_array = Excel::toArray([], $file);
        $rows = array_splice($parsed_array[0], 1);

        return DB::transaction(function () use ($rows, $file, $account_id, $business_id, $user_id) {
            $import = BankStatementImport::create([
                'business_id' => $business_id,
                'account_id' => $account_id,
                'original_filename' => $file->getClientOriginalName(),
                'imported_by' => $user_id,
            ]);

            $total = 0;
            foreach ($rows as $row) {
                if (empty($row[0])) {
                    continue;
                }

                try {
                    $date = \Carbon::parse($row[0])->toDateString();
                } catch (\Exception $e) {
                    continue;
                }

                BankStatementLine::create([
                    'bank_statement_import_id' => $import->id,
                    'transaction_date' => $date,
                    'description' => $row[1] ?? null,
                    'reference_number' => $row[2] ?? null,
                    'debit' => ! empty($row[3]) ? $row[3] : 0,
                    'credit' => ! empty($row[4]) ? $row[4] : 0,
                ]);
                $total++;
            }

            $import->total_lines = $total;
            $import->save();

            return $import->fresh('lines');
        });
    }

    /**
     * Matches unmatched lines against account_transactions on the same account
     * with the same type (credit=deposit, debit=withdrawal — same convention as
     * AccountReportsController's balance calc) and amount, within a 5-day window,
     * picking the closest date. Already-matched account_transactions (whether
     * matched by this import or a previous one) are never matched twice.
     */
    public function autoMatch($import_id, $business_id)
    {
        $import = BankStatementImport::where('business_id', $business_id)->findOrFail($import_id);

        $already_matched_ids = BankStatementLine::whereNotNull('matched_account_transaction_id')
            ->pluck('matched_account_transaction_id')->toArray();

        $matched_count = 0;

        $lines = $import->lines()->where('match_status', 'unmatched')->get();
        foreach ($lines as $line) {
            $is_credit = $line->credit > 0;
            $amount = $is_credit ? $line->credit : $line->debit;

            if (empty($amount)) {
                continue;
            }

            $candidate = AccountTransaction::where('account_id', $import->account_id)
                ->where('type', $is_credit ? 'credit' : 'debit')
                ->where('amount', $amount)
                ->whereNotIn('id', $already_matched_ids)
                ->whereBetween('operation_date', [
                    $line->transaction_date->copy()->subDays(5)->startOfDay(),
                    $line->transaction_date->copy()->addDays(5)->endOfDay(),
                ])
                ->orderByRaw('ABS(DATEDIFF(operation_date, ?))', [$line->transaction_date->toDateString()])
                ->first();

            if (! empty($candidate)) {
                $line->matched_account_transaction_id = $candidate->id;
                $line->match_status = 'auto_matched';
                $line->matched_at = \Carbon::now();
                $line->save();

                $already_matched_ids[] = $candidate->id;
                $matched_count++;
            }
        }

        $this->refreshMatchedCount($import);

        return $matched_count;
    }

    public function manualMatch($line_id, $account_transaction_id, $business_id, $user_id)
    {
        $line = BankStatementLine::whereHas('import', function ($q) use ($business_id) {
            $q->where('business_id', $business_id);
        })->findOrFail($line_id);

        $transaction = AccountTransaction::where('account_id', $line->import->account_id)->findOrFail($account_transaction_id);

        $line->matched_account_transaction_id = $transaction->id;
        $line->match_status = 'manual_matched';
        $line->matched_by = $user_id;
        $line->matched_at = \Carbon::now();
        $line->save();

        $this->refreshMatchedCount($line->import);

        return $line;
    }

    public function ignoreLine($line_id, $business_id)
    {
        $line = BankStatementLine::whereHas('import', function ($q) use ($business_id) {
            $q->where('business_id', $business_id);
        })->findOrFail($line_id);

        $line->match_status = 'ignored';
        $line->matched_account_transaction_id = null;
        $line->save();

        return $line;
    }

    protected function refreshMatchedCount(BankStatementImport $import)
    {
        $import->matched_lines = $import->lines()->whereIn('match_status', ['auto_matched', 'manual_matched'])->count();
        $import->save();
    }

    /**
     * Candidate account_transactions for the manual-match dropdown: same account,
     * not already linked to a bank statement line.
     */
    public function getUnmatchedAccountTransactions($account_id)
    {
        $already_matched_ids = BankStatementLine::whereNotNull('matched_account_transaction_id')
            ->pluck('matched_account_transaction_id')->toArray();

        return AccountTransaction::where('account_id', $account_id)
            ->whereNotIn('id', $already_matched_ids)
            ->orderBy('operation_date', 'desc')
            ->limit(200)
            ->get();
    }
}
