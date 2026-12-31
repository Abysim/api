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
        $schedule->command('telegram:custom-fetch')->runInBackground()->everyMinute();
        // In the foreground and before flickr-photo: the news publishing there looks at the last published photo.
        // No withoutOverlapping(): a killed run would hold the lock, and with it the photos, for a day.
        $schedule->command('flickr-photo:publish')->hourly();
        $schedule->command('flickr-photo')->withoutOverlapping()->runInBackground()->hourly();
        $schedule->command('queue:work-dynamic --max-workers=6 --max-time=55')->runInBackground()->everyMinute();
        $schedule->command('news:resume-orphaned')->everyFiveMinutes()->withoutOverlapping();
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
