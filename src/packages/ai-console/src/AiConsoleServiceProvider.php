<?php

namespace PanelAlpha\AiConsole;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\StepFailed;
use Laravel\Ai\Events\StreamingAgent;
use PanelAlpha\AiConsole\Console\SyncSkillsCommand;
use PanelAlpha\AiConsole\Http\Middleware\EnsureConsoleAvailable;
use PanelAlpha\AiConsole\Listeners\TracksConsoleTurns;
use PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAi;
use PanelAlpha\AiConsole\Storage\ConsoleConversationStore;
use ReflectionClass;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use PanelAlpha\AiConsole\Support\ConsoleSwitch;
use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\AiConsole\Vision\Vision;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;

/**
 * The AI Console package (`panelalpha/ai-console`): a chat with an AI agent
 * that works in the panel as the signed-in user.
 *
 * Built on laravel/ai (agents, conversation memory, skills, tool approvals,
 * streaming) and laravel/mcp (the client to the panel's own MCP server),
 * pushed to the browser over Reverb. It builds on the Client Area controller
 * (the user, the Connect AI keys and MCP tools, the panel settings) and the
 * Engine client, and names no host class.
 */
final class AiConsoleServiceProvider extends ServiceProvider
{
    /**
     * The bytes Reverb's HTTP API takes in one publish while the console is
     * installed: laravel/ai's `BroadcastAgent` publishes the console's stream
     * there, and its tool results run past Reverb's 10 kB default.
     */
    public const int REVERB_MAX_REQUEST_SIZE = 1_000_000;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-console.php', 'ai-console');

        // At least REVERB_MAX_REQUEST_SIZE; a larger REVERB_MAX_REQUEST_SIZE env stays.
        $maxRequestSize = 'reverb.servers.reverb.max_request_size';
        config([$maxRequestSize => max(Payload::int(config($maxRequestSize)) ?? 0, self::REVERB_MAX_REQUEST_SIZE)]);

        // One per worker: it remembers which steps carried images until they settle.
        $this->app->singleton(Vision::class);

        $this->app->singleton(ConsoleConversationStore::class, static fn (): ConsoleConversationStore => new ConsoleConversationStore(
            Settings::asString(config('ai.conversations.connection')),
        ));
    }

    public function boot(): void
    {
        // The model API key spends the operator's money: a copy of the SQLite
        // file alone must not hand it out, nor the free PanelAlpha AI key the Hub issued.
        $this->app->make(PanelSettings::class)->encryptAtRest(ConsoleProvider::SETTINGS['key'], PanelAlphaAi::KEY_SETTING);

        // laravel/ai's own conversation tables (the SDK only publishes its
        // migration), then the console's state next to them.
        $this->loadMigrationsFrom(dirname((string) (new ReflectionClass(AiServiceProvider::class))->getFileName(), 2).'/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        Event::listen(StreamingAgent::class, [TracksConsoleTurns::class, 'started']);
        Event::listen(StepCompleted::class, [TracksConsoleTurns::class, 'stepCompleted']);
        Event::listen(StepFailed::class, [Vision::class, 'stepFailed']);
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'ai-console');

        $this->publishes([__DIR__.'/../config/ai-console.php' => config_path('ai-console.php')], 'ai-console-config');
        $this->publishes([__DIR__.'/../resources/skills' => storage_path('app/ai-console/skills')], 'ai-console-skills');

        // A turn costs the server's model budget: a few a minute per user.
        RateLimiter::for('ai-console.turns', static fn (Request $request): Limit => Limit::perMinute(20)->by(
            'ai-console:'.(Payload::int($request->user()?->getAuthIdentifier()) ?? (string) $request->ip()),
        ));
        // "Check for updates" asks GitHub's API, which allows 60 requests an hour per address without a token.
        RateLimiter::for('ai-console.skills-sync', static function (Request $request): array {
            $by = 'ai-console-skills-sync:'.(Payload::int($request->user()?->getAuthIdentifier()) ?? (string) $request->ip());

            return [Limit::perMinute(3)->by($by.':minute'), Limit::perHour(20)->by($by.':hour')];
        });
        // A preference write costs nothing but a row: enough for a user flipping a switch.
        RateLimiter::for('ai-console.writes', static fn (Request $request): Limit => Limit::perMinute(30)->by(
            'ai-console-writes:'.(Payload::int($request->user()?->getAuthIdentifier()) ?? (string) $request->ip()),
        ));

        // The skills from PanelAlpha's GitHub repository, checked hourly (like `hub:report`: one server, never twice at once).
        $this->commands([SyncSkillsCommand::class]);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command(SyncSkillsCommand::class, ['--scheduled'])
                ->cron(self::skillsSchedule())
                ->onOneServer()
                ->withoutOverlapping()
                ->when(static fn (): bool => ConsoleSwitch::available())
                ->name('ai-console-skills-sync');
        });

        // `user-action` after `auth`, as on every Client Area route: a user who
        // must first change their password or set up the forced 2FA reaches
        // no conversation, turn or setting of the console until they have.
        Route::prefix('api/ai-console')
            ->middleware(['api', 'auth', EnsureConsoleAvailable::class, 'user-action'])
            ->group(__DIR__.'/../routes/ai-console.php');

        // The console is the user's own assistant in the browser, calling the
        // panel's MCP tools itself: its routes are never a tool of a key.
        $routes = array_values(array_filter(
            array_map(static fn (RoutingRoute $route): ?string => $route->getName(), Route::getRoutes()->getRoutes()),
            static fn (?string $name): bool => $name !== null && str_starts_with($name, 'ai-console.'),
        ));
        $this->app->make(McpToolCatalogue::class)->exclude(array_fill_keys($routes, 'The AI Console is the user\'s own assistant in the browser; it calls the MCP tools, it is not one.'));
    }

    /**
     * When the skills are checked: `ai-console.skills.remote.schedule`, else
     * hourly at a minute of this panel's own (from its app key), so the
     * panels do not all ask GitHub at once.
     */
    public static function skillsSchedule(): string
    {
        $cron = Settings::asString(config('ai-console.skills.remote.schedule'));

        return $cron ?? (crc32(Payload::string(config('app.key'))) % 60).' * * * *';
    }
}
