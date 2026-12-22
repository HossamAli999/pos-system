<?php

namespace App\Utils;

use App\Account;
use App\ChartOfAccountMapping;
use App\JournalEntry;
use App\JournalLine;
use App\Transaction;
use DB;

/**
 * Posts and reports on the double-entry general ledger. This ledger is entirely
 * additive/parallel to the existing app\Account / app\AccountTransaction cash
 * ledger — nothing here ever touches that table or AccountReportsController.
 * Every posting method is opt-in per business via isEnabled(); callers (the
 * PostJournalFor* listeners) must always call isEnabled() first and must never
 * let an exception from here escape into the original sell/purchase/expense
 * save that triggered it.
 */
class JournalUtil extends Util
{
    /**
     * Whether business.accounting_settings.enable_double_entry_accounting is on.
     * False (including for every pre-existing business, where the column is
     * simply null) means every listener must no-op.
     */
    public function isEnabled($business_id)
    {
        $business = \App\Business::find($business_id);
        if (empty($business) || empty($business->accounting_settings)) {
            return false;
        }

        return ! empty($business->accounting_settings['enable_double_entry_accounting']);
    }

    /**
     * Resolves a mapping_key (e.g. 'sales_income', 'accounts_receivable') to its
     * configured ChartOfAccount for the business. Throws — loudly, on purpose —
     * rather than silently posting to a wrong/default account when a business
     * hasn't finished configuring its mappings; every caller here is inside a
     * listener that catches broadly, so this never breaks the original save.
     */
    public function getMappedAccount($business_id, $mapping_key)
    {
        $mapping = ChartOfAccountMapping::where('business_id', $business_id)
            ->where('mapping_key', $mapping_key)
            ->with('chart_of_account')
            ->first();

        if (empty($mapping) || empty($mapping->chart_of_account)) {
            \Log::emergency("JournalUtil::getMappedAccount - no chart-of-account mapping for '{$mapping_key}' on business {$business_id}");

            throw new \InvalidArgumentException(__('gl.mapping_missing', ['key' => \Lang::has('gl.mapping_'.$mapping_key) ? __('gl.mapping_'.$mapping_key) : $mapping_key]));
        }

        return $mapping->chart_of_account;
    }

    /**
     * Posts one balanced journal entry. $lines is an array of
     * ['chart_of_account_id', 'debit', 'credit', 'contact_id'?, 'product_id'?, 'memo'?].
     * $source, when given, is any Eloquent model (or [source_type, source_id]) —
     * recorded as a polymorphic back-reference to what caused this entry.
     *
     * @return JournalEntry|null null if every line is zero (nothing to post)
     *
     * @throws \Exception if the lines don't balance
     */
    public function postEntry($business_id, array $lines, $entry_date, $entry_type, $source = null, $narration = null, $created_by = null, $location_id = null, $reversal_of_id = null)
    {
        $this->assertBelongsToBusiness($business_id, [
            'chart_of_accounts' => array_column($lines, 'chart_of_account_id'),
            'business_locations' => $location_id,
        ]);

        $total_debit = 0;
        $total_credit = 0;
        foreach ($lines as $line) {
            $total_debit += $line['debit'] ?? 0;
            $total_credit += $line['credit'] ?? 0;
        }

        if (round($total_debit, 4) !== round($total_credit, 4)) {
            throw new \InvalidArgumentException(__('gl.entry_not_balanced', ['debit' => $total_debit, 'credit' => $total_credit]));
        }

        if (empty(round($total_debit, 4))) {
            return null;
        }

        if (is_array($source)) {
            [$source_type, $source_id] = $source;
        } else {
            $source_type = ! empty($source) ? get_class($source) : null;
            $source_id = ! empty($source) ? $source->id : null;
        }

        return DB::transaction(function () use ($business_id, $lines, $entry_date, $entry_type, $source_type, $source_id, $narration, $created_by, $location_id, $reversal_of_id) {
            $journal_entry = JournalEntry::create([
                'business_id' => $business_id,
                'location_id' => $location_id,
                'entry_date' => $entry_date,
                'entry_type' => $entry_type,
                'source_type' => $source_type,
                'source_id' => $source_id,
                'reversal_of_id' => $reversal_of_id,
                'narration' => $narration,
                'is_posted' => 1,
                'created_by' => $created_by,
            ]);

            foreach ($lines as $line) {
                $line['journal_entry_id'] = $journal_entry->id;
                $line['debit'] = $line['debit'] ?? 0;
                $line['credit'] = $line['credit'] ?? 0;
                JournalLine::create($line);
            }

            return $journal_entry;
        });
    }

    /**
     * Reverses a posted entry with a mirrored entry (debits<->credits swapped)
     * rather than deleting it, keeping the ledger audit-safe. The reversal
     * keeps the entry's source and points back at it (reversal_of_id), so an
     * entry is reversed at most once and a reversal is never reversed.
     * $entry_date defaults to today; automatic reversals use the original
     * date so a period's figures keep matching its documents.
     *
     * @throws \InvalidArgumentException when it is already reversed or is a reversal
     */
    public function reverseEntry($journal_entry_id, $reason = null, $user_id = null, $entry_date = null)
    {
        $entry = JournalEntry::with('lines')->findOrFail($journal_entry_id);

        if (! empty($entry->reversal_of_id)) {
            throw new \InvalidArgumentException(__('gl.cannot_reverse_a_reversal'));
        }
        if ($this->isReversed($entry->id)) {
            throw new \InvalidArgumentException(__('gl.entry_already_reversed'));
        }

        $reversed_lines = $entry->lines->map(function ($line) {
            return [
                'chart_of_account_id' => $line->chart_of_account_id,
                'debit' => $line->credit,
                'credit' => $line->debit,
                'contact_id' => $line->contact_id,
                'product_id' => $line->product_id,
                'memo' => $line->memo,
            ];
        })->toArray();

        return $this->postEntry(
            $entry->business_id,
            $reversed_lines,
            $entry_date ?? \Carbon::now()->toDateString(),
            $entry->entry_type,
            ! empty($entry->source_type) ? [$entry->source_type, $entry->source_id] : null,
            $reason ?? __('gl.reversal_of', ['ref' => $entry->id]),
            $user_id,
            $entry->location_id,
            $entry->id
        );
    }

    public function isReversed($journal_entry_id)
    {
        return JournalEntry::where('reversal_of_id', $journal_entry_id)->exists();
    }

    /**
     * Entries posted from a source and still in force: not reversals
     * themselves and not reversed.
     */
    public function liveEntries($source_type, array $source_ids)
    {
        if (empty($source_ids)) {
            return collect();
        }

        return JournalEntry::with('lines')
            ->where('source_type', $source_type)
            ->whereIn('source_id', $source_ids)
            ->whereNull('reversal_of_id')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('journal_entries as r')
                    ->whereColumn('r.reversal_of_id', 'journal_entries.id')
                    ->whereNull('r.deleted_at');
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * Brings the ledger in line with a document. $entries is what the
     * document should have posted now, each ['lines', 'date', 'type',
     * 'narration', 'location_id']; an empty list means nothing (a deleted
     * or not-yet-final document). Entries that already match stay as they
     * are, so calling this again is harmless; a live entry with no match is
     * reversed on its own date and a new one with no match is posted.
     */
    public function syncSource($business_id, $source_type, $source_id, array $entries, $user_id = null)
    {
        $entries = array_values(array_filter(array_map(function ($entry) {
            $entry['lines'] = array_values(array_filter(array_map(function ($line) {
                $line['debit'] = round((float) ($line['debit'] ?? 0), 4);
                $line['credit'] = round((float) ($line['credit'] ?? 0), 4);

                return $line;
            }, $entry['lines']), function ($line) {
                return $line['debit'] != 0 || $line['credit'] != 0;
            }));
            $entry['date'] = \Carbon::parse($entry['date'])->toDateString();

            return $entry;
        }, $entries), function ($entry) {
            return ! empty($entry['lines']);
        }));

        $live = $this->liveEntries($source_type, [$source_id]);

        $signature = function ($date, $type, $location_id, $lines) {
            $lines = array_map(function ($l) {
                return implode('|', [$l['chart_of_account_id'], $l['contact_id'] ?? '', number_format($l['debit'], 4, '.', ''), number_format($l['credit'], 4, '.', '')]);
            }, $lines);
            sort($lines);

            return implode('#', [$date, $type, $location_id ?? '', implode(',', $lines)]);
        };
        // match entry by entry: what is unchanged stays, only the rest is reversed or posted
        $to_post = [];
        foreach ($entries as $entry) {
            $to_post[] = ['sig' => $signature($entry['date'], $entry['type'], $entry['location_id'] ?? null, $entry['lines']), 'entry' => $entry];
        }
        $to_reverse = [];
        foreach ($live as $entry) {
            $sig = $signature($entry->entry_date->toDateString(), $entry->entry_type, $entry->location_id, $entry->lines->map(function ($l) {
                return ['chart_of_account_id' => $l->chart_of_account_id, 'contact_id' => $l->contact_id, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit];
            })->all());
            $match = null;
            foreach ($to_post as $i => $candidate) {
                if ($candidate['sig'] === $sig) {
                    $match = $i;
                    break;
                }
            }
            if ($match === null) {
                $to_reverse[] = $entry;
            } else {
                unset($to_post[$match]);
            }
        }

        if (empty($to_reverse) && empty($to_post)) {
            return false;
        }

        DB::transaction(function () use ($business_id, $source_type, $source_id, $to_post, $to_reverse, $user_id) {
            foreach ($to_reverse as $entry) {
                $this->reverseEntry($entry->id, __('gl.reversal_of', ['ref' => $entry->id]), $user_id, $entry->entry_date->toDateString());
            }
            foreach ($to_post as $item) {
                $entry = $item['entry'];
                $this->postEntry($business_id, $entry['lines'], $entry['date'], $entry['type'], [$source_type, $source_id], $entry['narration'] ?? null, $user_id, $entry['location_id'] ?? null);
            }
        });

        return true;
    }

    /** Document types that post to the ledger. */
    const POSTING_TYPES = ['sell', 'sell_return', 'purchase', 'purchase_return', 'expense', 'expense_refund', 'stock_adjustment'];

    /**
     * Posts, replaces or (with $deleted) reverses what a document has in the
     * ledger, by its type. Safe to call any number of times.
     */
    public function syncTransaction($transaction, $deleted = false)
    {
        if (! is_object($transaction)) {
            $transaction = Transaction::findOrFail($transaction);
        }
        if (! in_array($transaction->type, self::POSTING_TYPES)) {
            return false;
        }

        $entries = $deleted ? [] : $this->transactionEntries($transaction);

        return $this->syncSource($transaction->business_id, Transaction::class, $transaction->id, $entries, auth()->id() ?? $transaction->created_by);
    }

    /**
     * syncTransaction() for a business with the ledger on, never throwing:
     * a ledger problem (say, a mapping not set up yet) is logged and must not
     * stop the sale, purchase or deletion that triggered it.
     */
    public function syncTransactionSafely($transaction, $deleted = false)
    {
        try {
            if (empty($transaction) || ! $this->isEnabled($transaction->business_id)) {
                return false;
            }

            return $this->syncTransaction($transaction, $deleted);
        } catch (\Throwable $e) {
            \Log::error('JournalUtil::syncTransaction failed for transaction '.($transaction->id ?? '?').': '.$e->getMessage());

            return false;
        }
    }

    /**
     * Reverses everything posted from a document being deleted: its own
     * entries and those of its payments (which a foreign-key cascade may
     * remove without any payment event).
     */
    public function reverseForDeletedTransaction($transaction)
    {
        try {
            if (empty($transaction) || ! $this->isEnabled($transaction->business_id)) {
                return;
            }
            $this->syncTransaction($transaction, true);
            foreach (\App\TransactionPayment::where('transaction_id', $transaction->id)->pluck('id') as $payment_id) {
                $this->syncSource($transaction->business_id, \App\TransactionPayment::class, $payment_id, []);
            }
        } catch (\Throwable $e) {
            \Log::error('JournalUtil::reverseForDeletedTransaction failed for transaction '.$transaction->id.': '.$e->getMessage());
        }
    }

    /**
     * What a document should have in the ledger now.
     */
    protected function transactionEntries($transaction)
    {
        $business_id = $transaction->business_id;
        $entry = function ($lines, $type, $narration) use ($transaction) {
            return ['lines' => $lines, 'date' => $transaction->transaction_date, 'type' => $type, 'narration' => $narration, 'location_id' => $transaction->location_id];
        };
        $total = round((float) $transaction->final_total, 4);

        switch ($transaction->type) {
            case 'sell':
                // drafts, quotations and orders create no obligation yet
                if ($transaction->status != 'final') {
                    return [];
                }
                $tax = round((float) $transaction->tax_amount, 4);
                $lines = [
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'accounts_receivable')->id, 'debit' => $total, 'credit' => 0, 'contact_id' => $transaction->contact_id],
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'sales_income')->id, 'debit' => 0, 'credit' => $total - $tax],
                ];
                if ($tax > 0) {
                    $lines[] = ['chart_of_account_id' => $this->getMappedAccount($business_id, 'sales_tax_payable')->id, 'debit' => 0, 'credit' => $tax];
                }
                $entries = [$entry($lines, 'sell', __('gl.narration_sell', ['ref' => $transaction->invoice_no]))];

                $cogs = $this->calculateCogsForSell($transaction);
                if ($cogs > 0) {
                    $entries[] = $entry([
                        ['chart_of_account_id' => $this->getMappedAccount($business_id, 'cogs_expense')->id, 'debit' => $cogs, 'credit' => 0],
                        ['chart_of_account_id' => $this->getMappedAccount($business_id, 'inventory_asset')->id, 'debit' => 0, 'credit' => $cogs],
                    ], 'sell', __('gl.narration_cogs', ['ref' => $transaction->invoice_no]));
                }

                return $entries;

            case 'sell_return':
                $tax = round((float) $transaction->tax_amount, 4);
                $lines = [
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'sales_income')->id, 'debit' => $total - $tax, 'credit' => 0],
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'accounts_receivable')->id, 'debit' => 0, 'credit' => $total, 'contact_id' => $transaction->contact_id],
                ];
                if ($tax > 0) {
                    $lines[] = ['chart_of_account_id' => $this->getMappedAccount($business_id, 'sales_tax_payable')->id, 'debit' => $tax, 'credit' => 0];
                }
                $entries = [$entry($lines, 'sell_return', __('gl.narration_sell_return', ['ref' => $transaction->invoice_no]))];

                $cost = $this->calculateReturnedCost($transaction);
                if ($cost > 0) {
                    $entries[] = $entry([
                        ['chart_of_account_id' => $this->getMappedAccount($business_id, 'inventory_asset')->id, 'debit' => $cost, 'credit' => 0],
                        ['chart_of_account_id' => $this->getMappedAccount($business_id, 'cogs_expense')->id, 'debit' => 0, 'credit' => $cost],
                    ], 'sell_return', __('gl.narration_sell_return_cost', ['ref' => $transaction->invoice_no]));
                }

                return $entries;

            case 'purchase':
                // ordered or pending stock is not ours yet
                if ($transaction->status != 'received') {
                    return [];
                }

                return [$entry([
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'inventory_asset')->id, 'debit' => $total, 'credit' => 0],
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'accounts_payable')->id, 'debit' => 0, 'credit' => $total, 'contact_id' => $transaction->contact_id],
                ], 'purchase', __('gl.narration_purchase', ['ref' => $transaction->ref_no]))];

            case 'purchase_return':
                return [$entry([
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'accounts_payable')->id, 'debit' => $total, 'credit' => 0, 'contact_id' => $transaction->contact_id],
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'inventory_asset')->id, 'debit' => 0, 'credit' => $total],
                ], 'purchase_return', __('gl.narration_purchase_return', ['ref' => $transaction->ref_no]))];

            case 'expense':
            case 'expense_refund':
                $expense = ['chart_of_account_id' => $this->getMappedAccount($business_id, 'expense_general')->id, 'debit' => $total, 'credit' => 0];
                $payable = ['chart_of_account_id' => $this->getMappedAccount($business_id, 'accounts_payable')->id, 'debit' => 0, 'credit' => $total, 'contact_id' => $transaction->contact_id];
                if ($transaction->type == 'expense_refund') {
                    [$expense['debit'], $expense['credit'], $payable['debit'], $payable['credit']] = [0, $total, $total, 0];
                }

                return [$entry([$expense, $payable], 'expense', __('gl.narration_expense', ['ref' => $transaction->ref_no]))];

            case 'stock_adjustment':
                // total_amount_recovered (insurance, damage recovery) is not booked separately yet
                return [$entry([
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'inventory_shrinkage_expense')->id, 'debit' => $total, 'credit' => 0],
                    ['chart_of_account_id' => $this->getMappedAccount($business_id, 'inventory_asset')->id, 'debit' => 0, 'credit' => $total],
                ], 'stock_adjustment', __('gl.narration_stock_adjustment', ['ref' => $transaction->ref_no]))];
        }

        return [];
    }

    /** Kept for callers of the old API: posts (or replaces) a sale's entries. */
    public function postForSell($transaction)
    {
        return $this->syncTransaction($transaction);
    }

    public function postForPurchase($transaction)
    {
        return $this->syncTransaction($transaction);
    }

    public function postForExpense($expense)
    {
        return $this->syncTransaction($expense);
    }

    public function postForStockAdjustment($stockAdjustment)
    {
        return $this->syncTransaction($stockAdjustment);
    }

    /**
     * A sale's cost of goods sold, from the purchase lines each sold unit
     * was mapped to (transaction_sell_lines_purchase_lines), for the whole
     * quantity sold: a later return books its cost back on its own date.
     * Sell lines with no mapping yet fall back to the variation's
     * default_purchase_price.
     */
    protected function calculateCogsForSell($transaction)
    {
        $linked_cost = DB::table('transaction_sell_lines_purchase_lines as tspl')
            ->join('transaction_sell_lines as tsl', 'tspl.sell_line_id', '=', 'tsl.id')
            ->join('purchase_lines as pl', 'tspl.purchase_line_id', '=', 'pl.id')
            ->where('tsl.transaction_id', $transaction->id)
            ->selectRaw('SUM(tspl.quantity * pl.purchase_price_inc_tax) as total')
            ->value('total');

        $unlinked_cost = DB::table('transaction_sell_lines as tsl')
            ->join('variations as v', 'tsl.variation_id', '=', 'v.id')
            ->where('tsl.transaction_id', $transaction->id)
            ->where('tsl.children_type', '!=', 'combo')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('transaction_sell_lines_purchase_lines as tspl')->whereColumn('tspl.sell_line_id', 'tsl.id');
            })
            ->selectRaw('SUM(tsl.quantity * v.default_purchase_price) as total')
            ->value('total');

        return round((float) $linked_cost + (float) $unlinked_cost, 4);
    }

    /**
     * The cost of what a sell return took back, valued like the sale's COGS:
     * the returned share of each mapped purchase line, or the default
     * purchase price for lines without a mapping.
     */
    protected function calculateReturnedCost($sell_return)
    {
        if (empty($sell_return->return_parent_id)) {
            return 0;
        }

        $linked_cost = DB::table('transaction_sell_lines_purchase_lines as tspl')
            ->join('transaction_sell_lines as tsl', 'tspl.sell_line_id', '=', 'tsl.id')
            ->join('purchase_lines as pl', 'tspl.purchase_line_id', '=', 'pl.id')
            ->where('tsl.transaction_id', $sell_return->return_parent_id)
            ->selectRaw('SUM(tspl.qty_returned * pl.purchase_price_inc_tax) as total')
            ->value('total');

        $unlinked_cost = DB::table('transaction_sell_lines as tsl')
            ->join('variations as v', 'tsl.variation_id', '=', 'v.id')
            ->where('tsl.transaction_id', $sell_return->return_parent_id)
            ->where('tsl.children_type', '!=', 'combo')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('transaction_sell_lines_purchase_lines as tspl')->whereColumn('tspl.sell_line_id', 'tsl.id');
            })
            ->selectRaw('SUM(tsl.quantity_returned * v.default_purchase_price) as total')
            ->value('total');

        return round((float) $linked_cost + (float) $unlinked_cost, 4);
    }

    /**
     * Posts, replaces or reverses a payment's cash entry. Called when a
     * payment is added ($formInput is what the form sent), edited or
     * deleted ($deleted). A payment that is part of a bulk "pay due" payment
     * posts nothing itself: its parent carries the cash, so an event on it
     * re-syncs the parent instead.
     */
    public function syncPayment($payment, array $formInput = [], $deleted = false)
    {
        if (! empty($payment->parent_id)) {
            $parent = \App\TransactionPayment::find($payment->parent_id);
            if (! empty($parent)) {
                $this->syncPayment($parent);
            }

            return $this->syncSource($payment->business_id, \App\TransactionPayment::class, $payment->id, []);
        }

        $entries = $deleted ? [] : $this->paymentEntries($payment, $formInput);

        return $this->syncSource($payment->business_id, \App\TransactionPayment::class, $payment->id, $entries, $payment->created_by);
    }

    public function syncPaymentSafely($payment, array $formInput = [], $deleted = false)
    {
        try {
            if (empty($payment->business_id) || ! $this->isEnabled($payment->business_id)) {
                return false;
            }

            return $this->syncPayment($payment, $formInput, $deleted);
        } catch (\Throwable $e) {
            \Log::error('JournalUtil::syncPayment failed for payment '.($payment->id ?? '?').': '.$e->getMessage());

            return false;
        }
    }

    /**
     * The cash side of a payment: cash (the payment account's linked
     * chart account, or the "cash_default" mapping when it has none)
     * against the receivable or payable it settles. Payroll and advance
     * payments post nothing here (payroll posts its own entry; an advance
     * moves no cash).
     */
    protected function paymentEntries($payment, array $formInput = [])
    {
        if ($payment->method == 'advance' || $payment->amount == 0) {
            return [];
        }

        $transaction = ! empty($payment->transaction_id) ? Transaction::find($payment->transaction_id) : null;
        $transaction_type = $transaction->type ?? ($formInput['transaction_type'] ?? null);

        $contra_mapping = [
            'sell' => 'accounts_receivable',
            'sell_return' => 'accounts_receivable',
            'purchase' => 'accounts_payable',
            'purchase_return' => 'accounts_payable',
            'expense' => 'accounts_payable',
            'expense_refund' => 'accounts_payable',
        ];

        if (empty($transaction)) {
            // a bulk "pay due" payment for a contact: settles their sales or purchases
            if (empty($transaction_type)) {
                $contact_type = \App\Contact::where('id', $payment->payment_for)->value('type');
                $transaction_type = $contact_type == 'supplier' ? 'purchase' : 'sell';
            }
            if (! in_array($transaction_type, ['sell', 'purchase'])) {
                return [];
            }
            // its stored payment_type says which way the cash went (reverse payments included)
            $cash_is_debit = ! empty($payment->payment_type) ? $payment->payment_type == 'credit' : $transaction_type == 'sell';
        } else {
            if (! isset($contra_mapping[$transaction_type])) {
                return [];
            }
            // cash comes in for a sale, a purchase return or an expense refund
            $cash_is_debit = in_array($transaction_type, ['sell', 'purchase_return', 'expense_refund']);
            if (! empty($payment->is_return)) {
                $cash_is_debit = ! $cash_is_debit;
            }
        }

        $cash_account_id = $this->cashAccountFor($payment);
        if (empty($cash_account_id)) {
            return [];
        }
        $contra_account_id = $this->getMappedAccount($payment->business_id, $contra_mapping[$transaction_type])->id;
        $amount = round((float) $payment->amount, 4);

        $cash = ['chart_of_account_id' => $cash_account_id, 'debit' => $cash_is_debit ? $amount : 0, 'credit' => $cash_is_debit ? 0 : $amount];
        $contra = ['chart_of_account_id' => $contra_account_id, 'debit' => $cash_is_debit ? 0 : $amount, 'credit' => $cash_is_debit ? $amount : 0, 'contact_id' => $payment->payment_for];

        return [[
            'lines' => $cash_is_debit ? [$cash, $contra] : [$contra, $cash],
            'date' => $payment->paid_on ?? \Carbon::now(),
            'type' => 'payment',
            'narration' => __('gl.narration_payment', ['ref' => $payment->payment_ref_no]),
            'location_id' => $transaction->location_id ?? null,
        ]];
    }

    /**
     * The chart account a payment's cash sits in: its payment account's
     * linked chart account, else the business's "cash_default" mapping.
     * Null (logged) when neither is set, so the payment posts nothing.
     */
    protected function cashAccountFor($payment)
    {
        if (! empty($payment->account_id)) {
            $coa_id = Account::where('id', $payment->account_id)->value('chart_of_account_id');
            if (! empty($coa_id)) {
                return $coa_id;
            }
        }

        $mapped = ChartOfAccountMapping::where('business_id', $payment->business_id)->where('mapping_key', 'cash_default')->value('chart_of_account_id');
        if (empty($mapped)) {
            \Log::warning("JournalUtil - payment {$payment->id} has no payment account linked to the chart and no 'cash_default' mapping; nothing posted");
        }

        return $mapped;
    }

    /** Kept for callers of the old API. */
    public function postForPayment($transactionPayment, $formInput)
    {
        return $this->syncPayment($transactionPayment, (array) $formInput);
    }

    /**
     * Posts payroll's single combined entry (Dr Salary Expense / Cr Cash) — called
     * directly by PayrollUtil::postPayrollRunToLedger() right after it books the
     * same amount into the legacy ledger, rather than via a listener, because that
     * method always creates and pays a run in one atomic step.
     */
    public function postForPayroll($business_id, $account_id, $amount, $entry_date, $payrollRun, $user_id = null)
    {
        $account = Account::find($account_id);
        if (empty($account) || empty($account->chart_of_account_id)) {
            \Log::emergency("JournalUtil::postForPayroll - payment account {$account_id} has no linked chart_of_account for business {$business_id}");

            return null;
        }

        $expense_account = $this->getMappedAccount($business_id, 'payroll_expense');

        $lines = [
            ['chart_of_account_id' => $expense_account->id, 'debit' => $amount, 'credit' => 0],
            ['chart_of_account_id' => $account->chart_of_account_id, 'debit' => 0, 'credit' => $amount],
        ];

        return $this->postEntry($business_id, $lines, $entry_date, 'payroll', $payrollRun, __('gl.narration_payroll'), $user_id);
    }

    /*
     * The ledger reports below take $location_ids: null for the whole
     * business, or a list of locations, which leaves out the entries of
     * other locations and the business-wide ones (no location: manual
     * entries, payroll).
     */
    public function getTrialBalance($business_id, $end_date = null, $location_ids = null)
    {
        $query = JournalLine::join('journal_entries as je', 'journal_lines.journal_entry_id', '=', 'je.id')
            ->whereNull('je.deleted_at')->where('je.is_posted', 1)
            ->join('chart_of_accounts as coa', 'journal_lines.chart_of_account_id', '=', 'coa.id')
            ->where('je.business_id', $business_id)
            ->when($location_ids !== null, fn ($q) => $q->whereIn('je.location_id', $location_ids));

        if (! empty($end_date)) {
            $query->whereDate('je.entry_date', '<=', $end_date);
        }

        return $query->groupBy('coa.id', 'coa.code', 'coa.name', 'coa.account_category')
            ->selectRaw('coa.id, coa.code, coa.name, coa.account_category, SUM(journal_lines.debit) as total_debit, SUM(journal_lines.credit) as total_credit')
            ->orderBy('coa.code')
            ->get();
    }

    public function getGeneralLedgerForAccount($business_id, $chart_of_account_id, $start_date = null, $end_date = null, $location_ids = null)
    {
        $query = JournalLine::join('journal_entries as je', 'journal_lines.journal_entry_id', '=', 'je.id')
            ->whereNull('je.deleted_at')->where('je.is_posted', 1)
            ->where('je.business_id', $business_id)
            ->when($location_ids !== null, fn ($q) => $q->whereIn('je.location_id', $location_ids))
            ->where('journal_lines.chart_of_account_id', $chart_of_account_id);

        if (! empty($start_date) && ! empty($end_date)) {
            $query->whereDate('je.entry_date', '>=', $start_date)->whereDate('je.entry_date', '<=', $end_date);
        }

        return $query->select('journal_lines.*', 'je.entry_date', 'je.entry_type', 'je.narration', 'je.reference_number', 'je.id as journal_entry_id')
            ->orderBy('je.entry_date', 'asc')
            ->get();
    }

    public function getProfitAndLoss($business_id, $start_date, $end_date, $location_ids = null)
    {
        $rows = JournalLine::join('journal_entries as je', 'journal_lines.journal_entry_id', '=', 'je.id')
            ->whereNull('je.deleted_at')->where('je.is_posted', 1)
            ->join('chart_of_accounts as coa', 'journal_lines.chart_of_account_id', '=', 'coa.id')
            ->where('je.business_id', $business_id)
            ->when($location_ids !== null, fn ($q) => $q->whereIn('je.location_id', $location_ids))
            ->whereIn('coa.account_category', ['income', 'expense'])
            ->whereDate('je.entry_date', '>=', $start_date)
            ->whereDate('je.entry_date', '<=', $end_date)
            ->groupBy('coa.id', 'coa.name', 'coa.account_category')
            ->selectRaw('coa.id, coa.name, coa.account_category, SUM(journal_lines.credit) - SUM(journal_lines.debit) as net_amount')
            ->get();

        $income = $rows->where('account_category', 'income')->values();
        $expense = $rows->where('account_category', 'expense')->map(function ($row) {
            $row->net_amount = $row->net_amount * -1;

            return $row;
        })->values();

        $total_income = $income->sum('net_amount');
        $total_expense = $expense->sum('net_amount');

        return [
            'income' => $income,
            'expense' => $expense,
            'total_income' => $total_income,
            'total_expense' => $total_expense,
            'net_profit' => $total_income - $total_expense,
        ];
    }

    public function getBalanceSheet($business_id, $as_of_date, $location_ids = null)
    {
        $rows = JournalLine::join('journal_entries as je', 'journal_lines.journal_entry_id', '=', 'je.id')
            ->whereNull('je.deleted_at')->where('je.is_posted', 1)
            ->join('chart_of_accounts as coa', 'journal_lines.chart_of_account_id', '=', 'coa.id')
            ->where('je.business_id', $business_id)
            ->when($location_ids !== null, fn ($q) => $q->whereIn('je.location_id', $location_ids))
            ->whereIn('coa.account_category', ['asset', 'liability', 'equity'])
            ->whereDate('je.entry_date', '<=', $as_of_date)
            ->groupBy('coa.id', 'coa.name', 'coa.account_category')
            ->selectRaw('coa.id, coa.name, coa.account_category, SUM(journal_lines.debit) - SUM(journal_lines.credit) as net_amount')
            ->get();

        $assets = $rows->where('account_category', 'asset')->values();
        $liabilities = $rows->where('account_category', 'liability')->map(function ($row) {
            $row->net_amount = $row->net_amount * -1;

            return $row;
        })->values();
        $equity = $rows->where('account_category', 'equity')->map(function ($row) {
            $row->net_amount = $row->net_amount * -1;

            return $row;
        })->values();

        $total_assets = $assets->sum('net_amount');
        $total_liabilities = $liabilities->sum('net_amount');
        $total_equity = $equity->sum('net_amount');

        return [
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'total_assets' => $total_assets,
            'total_liabilities' => $total_liabilities,
            'total_equity' => $total_equity,
            //Retained earnings aren't posted as their own entry — this plug shows
            //what they'd need to be for the sheet to balance (assets = liabilities + equity).
            'retained_earnings_plug' => $total_assets - $total_liabilities - $total_equity,
        ];
    }
}
