<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $env = config('app.env');
        $email = config('mail.username');

        // Backups on any real install (this used to run only when APP_ENV=live,
        // so a typical APP_ENV=production install never backed up). Old
        // backups are pruned first per config/backup.php's cleanup rules.
        if (! in_array($env, ['local', 'testing', 'demo'])) {
            $schedule->command('backup:clean')->dailyAt('23:40');
            $schedule->command('backup:run')->dailyAt('23:50');
        }

        // the daily jobs, on any real install (they used to run only when
        // APP_ENV=live, so a usual APP_ENV=production install never ran them)
        if (! in_array($env, ['local', 'testing', 'demo'])) {

            //Schedule to create recurring invoices and expenses
            $schedule->command('pos:generateSubscriptionInvoices')->dailyAt('23:30');
            $schedule->command('pos:generateRecurringExpense')->dailyAt('23:35');
            $schedule->command('pos:updateRewardPoints')->dailyAt('23:45');

            $schedule->command('pos:autoSendPaymentReminder')->dailyAt('8:00');

            //Only actually posts anything for businesses that have both fixed
            //assets configured and Phase 3's GL enabled — a no-op otherwise.
            $schedule->command('pos:runFixedAssetDepreciation')->monthlyOn(1, '01:00');
        }

        if ($env === 'demo') {
            //IMPORTANT NOTE: This command will delete all business details and create dummy business, run only in demo server.
            $schedule->command('pos:dummyBusiness')
                    ->cron('0 */3 * * *')
                    //->everyThirtyMinutes()
                    ->emailOutputTo($email);
        }
    }

    /**
     * Register the Closure based commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
}
