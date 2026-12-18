<?php

namespace App\Listeners;

use App\Events\PurchaseCreatedOrModified;
use App\Utils\JournalUtil;

class PostJournalForPurchase
{
    protected $journalUtil;

    public function __construct(JournalUtil $journalUtil)
    {
        $this->journalUtil = $journalUtil;
    }

    public function handle(PurchaseCreatedOrModified $event)
    {
        // the deletion itself is reversed by Transaction::deleting (JournalUtil::reverseForDeletedTransaction)
        if (! empty($event->isDeleted)) {
            return;
        }

        $this->journalUtil->syncTransactionSafely($event->transaction);
    }
}
