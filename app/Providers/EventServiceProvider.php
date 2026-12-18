<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array
     */
    protected $listen = [
        // 'App\Events\Event' => [
        //     'App\Listeners\EventListener',
        // ],
        \App\Events\TransactionPaymentAdded::class => [
            \App\Listeners\AddAccountTransaction::class,
            \App\Listeners\PostJournalForPayment::class,
            \App\Listeners\DispatchWebhooks::class,
        ],

        \App\Events\TransactionPaymentUpdated::class => [
            \App\Listeners\UpdateAccountTransaction::class,
            \App\Listeners\SyncJournalForPaymentUpdate::class,
        ],

        \App\Events\TransactionPaymentDeleted::class => [
            \App\Listeners\DeleteAccountTransaction::class,
            \App\Listeners\ReverseJournalForPayment::class,
        ],

        \App\Events\SellCreatedOrModified::class => [
            \App\Listeners\PostJournalForSell::class,
            \App\Listeners\DispatchWebhooks::class,
        ],

        \App\Events\PurchaseCreatedOrModified::class => [
            \App\Listeners\PostJournalForPurchase::class,
            \App\Listeners\DispatchWebhooks::class,
        ],

        \App\Events\ExpenseCreatedOrModified::class => [
            \App\Listeners\PostJournalForExpense::class,
        ],

        \App\Events\StockAdjustmentCreatedOrModified::class => [
            \App\Listeners\PostJournalForStockAdjustment::class,
        ],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {

        //
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     *
     * @return bool
     */
    public function shouldDiscoverEvents()
    {
        return false;
    }
}
