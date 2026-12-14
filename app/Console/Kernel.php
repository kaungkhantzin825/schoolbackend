<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Expired sign-in tokens are already refused; this only removes the
        // rows. Needs the usual Laravel cron entry on the server
        // (`* * * * * php artisan schedule:run`) — harmless without it.
        $schedule->command('sanctum:prune-expired --hours=24')->daily();

        // Online payments whose gateway callback never arrived.
        $schedule->command('billing:sync-payments')->everyTenMinutes()->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
