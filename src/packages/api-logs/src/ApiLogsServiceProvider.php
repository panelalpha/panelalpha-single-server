<?php

namespace PanelAlpha\ApiLogs;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The API activity log: the config (`api-logs.retention_days`), the
 * migration that lets the table hold admins' calls, and the daily
 * `prune-api-activity-logs` entry. The writers and the listings are the
 * products' own; they record through {@see ApiActivityRecorder}.
 */
final class ApiLogsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/api-logs.php', 'api-logs');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // Same frequency as client-area's `prune-client-area-tables` and, as there, no overlap guard.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('model:prune', ['--model' => [ApiActivityLog::class]])
                ->daily()
                ->name('prune-api-activity-logs');
        });
    }
}
