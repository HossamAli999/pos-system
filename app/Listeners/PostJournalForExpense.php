<?php

namespace App\Listeners;

use App\Events\ExpenseCreatedOrModified;
use App\Utils\JournalUtil;

class PostJournalForExpense
{
    protected $journalUtil;

    public function __construct(JournalUtil $journalUtil)
    {
        $this->journalUtil = $journalUtil;
    }

    public function handle(ExpenseCreatedOrModified $event)
    {
        // the deletion itself is reversed by Transaction::deleting (JournalUtil::reverseForDeletedTransaction)
        if (! empty($event->isDeleted)) {
            return;
        }

        $this->journalUtil->syncTransactionSafely($event->expense);
    }
}
