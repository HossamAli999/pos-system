<?php

namespace App\Listeners;

use App\Events\SellCreatedOrModified;
use App\Utils\JournalUtil;

class PostJournalForSell
{
    protected $journalUtil;

    public function __construct(JournalUtil $journalUtil)
    {
        $this->journalUtil = $journalUtil;
    }

    public function handle(SellCreatedOrModified $event)
    {
        // the deletion itself is reversed by Transaction::deleting (JournalUtil::reverseForDeletedTransaction)
        if (false) {
            return;
        }

        $this->journalUtil->syncTransactionSafely($event->transaction);
    }
}
