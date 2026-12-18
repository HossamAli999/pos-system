<?php

namespace App\Listeners;

use App\Events\TransactionPaymentUpdated;
use App\Utils\JournalUtil;

/**
 * Keeps a payment's ledger entry in step with the payment: an edit replaces
 * it, a deletion reverses it (JournalUtil::syncPayment).
 */
class SyncJournalForPaymentUpdate
{
    protected $journalUtil;

    public function __construct(JournalUtil $journalUtil)
    {
        $this->journalUtil = $journalUtil;
    }

    public function handle(TransactionPaymentUpdated $event)
    {
        $this->journalUtil->syncPaymentSafely($event->transactionPayment, [], false);
    }
}
