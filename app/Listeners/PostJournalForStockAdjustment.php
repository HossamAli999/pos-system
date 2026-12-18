<?php

namespace App\Listeners;

use App\Events\StockAdjustmentCreatedOrModified;
use App\Utils\JournalUtil;

class PostJournalForStockAdjustment
{
    protected $journalUtil;

    public function __construct(JournalUtil $journalUtil)
    {
        $this->journalUtil = $journalUtil;
    }

    public function handle(StockAdjustmentCreatedOrModified $event)
    {
        // the deletion itself is reversed by Transaction::deleting (JournalUtil::reverseForDeletedTransaction)
        if (($event->action ?? null) == 'deleted') {
            return;
        }

        $this->journalUtil->syncTransactionSafely($event->stockAdjustment);
    }
}
