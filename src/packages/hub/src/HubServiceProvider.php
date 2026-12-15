<?php

namespace PanelAlpha\Hub;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use PanelAlpha\Hub\Console\HubDisconnectCommand;
use PanelAlpha\Hub\Console\HubEventsCommand;
use PanelAlpha\Hub\Console\HubReportCommand;

/**
 * PanelAlpha Hub: the config (`hub.url`), the `hub_events` outbox, the
 * `hub:report`, `hub:events` and `hub:disconnect` commands, the report's
 * five-minute and the events' one-minute schedule, and PanelAlpha Go's
 * catalog for the Client Area (`/api/go/*`, the same in every product). The
 * product that installs the package binds `Contracts\HubSettings` (where the
 * pairing lives) and `Contracts\HubPanel` (what the panel tells the Hub);
 * sign-in and the pairing's HTTP routes are the product's own.
 */
final class HubServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hub.php', 'hub');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->commands([HubReportCommand::class, HubEventsCommand::class, HubDisconnectCommand::class]);

        // The Go catalog's search box asks as the user types (debounced); Go allows 240 a minute per account.
        RateLimiter::for('hub.go', function (Request $request): Limit {
            /** @var int|string|null $id */
            $id = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(120)->by($id !== null ? (string) $id : (string) $request->ip());
        });

        // The onboarding's PanelAlpha Go source, for a signed-in Client Area user (contract §10).
        Route::prefix('api/go')->middleware(['api', 'auth', 'throttle:hub.go'])->group(function (): void {
            require __DIR__.'/../routes/go.php';
        });

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command(HubReportCommand::class)
                ->everyFiveMinutes()
                ->onOneServer()
                ->withoutOverlapping()
                ->name('hub-report');
            $schedule->command(HubEventsCommand::class)
                ->everyMinute()
                ->onOneServer()
                ->withoutOverlapping()
                ->name('hub-events');
        });
    }
}
