<?php

namespace App\Providers;

use Closure;
use App\Actions\Users\CreateUser;
use App\Mail\EngineMailRelay;
use App\Auth\PendingUserActions;
use App\Mail\LogSentMail;
use App\Mail\LogSummaryTransport;
use App\Mail\PanelMessageId;
use App\Models\Setting;
use App\Services\Auth\SingleUserSocialResolver;
use App\Support\Atarim;
use App\Support\BroadcastQueue;
use App\Support\JobOfANewerRelease;
use App\Support\MailQueueRoutes;
use App\Support\OversizedRouteIds;
use App\Support\QueueJobOwners;
use App\Support\ClockSafeRateLimiter;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Foundation\Application;
use App\Support\ScheduleOverlapMutex;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Support\Facades\Log;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\QueueRoutes;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use App\Support\PanelLanguageList;
use App\Support\EngineServerIpv4Addresses;
use App\Support\EngineSystemInfo;
use App\Support\HomePayloadForUser;
use App\Support\HubGoCatalogAccess;
use App\Support\PanelSettingsStore;
use App\Support\SettingsPanelUrl;
use App\Support\NotificationRetries;
use PanelAlpha\ClientArea\Contracts\AtarimSettings;
use PanelAlpha\ClientArea\Contracts\ClientAreaHome;
use PanelAlpha\ClientArea\Contracts\UserActionGate;
use PanelAlpha\ClientArea\Contracts\FirstUserCreator;
use PanelAlpha\ClientArea\Contracts\GoCatalogAccess;
use PanelAlpha\ClientArea\Contracts\PanelLanguages;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Contracts\ServerIpv4Addresses;
use PanelAlpha\ClientArea\Contracts\EngineSystemInfoCache;
use PanelAlpha\ClientArea\Contracts\SocialUserResolver;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\Exceptions\EngineNotConfiguredException;

class AppServiceProvider extends ServiceProvider
{
    /** The most of a password bcrypt reads. */
    public const int PASSWORD_MAX_BYTES = 72;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Every limiter (login, two-factor, API keys, throttle:*) must survive a
        // server clock that is corrected after running ahead.
        $this->app->extend(RateLimiter::class, fn (RateLimiter $limiter, Application $app): RateLimiter => new ClockSafeRateLimiter(
            $app->make('cache')->driver($app->make('config')->get('cache.limiter')),
        ));

        // Every `withoutOverlapping()` lock of the schedule, the packages' included: a lifetime that fits
        // the task, so a scheduler killed mid-run does not block it for a day (ScheduleOverlapMutex).
        $this->app->bind(EventMutex::class, ScheduleOverlapMutex::class);

        // The one Engine of this single-engine panel; credentials are set with
        // `php artisan settings:set engine-api-url|engine-api-token`, the
        // pinned CA certificate with `settings:set engine-api-ca` and the
        // server's public API address with `settings:set engine-public-url`.
        $this->app->bind(EngineConnection::class, function () {
            $url = rtrim((string) Setting::get('engine-api-url'), '/');
            $token = (string) Setting::get('engine-api-token');
            $ca = Setting::get('engine-api-ca');
            $publicUrl = rtrim((string) Setting::get('engine-public-url'), '/');

            if ($url === '' || $token === '') {
                throw new EngineNotConfiguredException(
                    'Engine connection is not configured. Set engine-api-url and engine-api-token via settings:set.',
                );
            }

            return new EngineConnection(
                EngineConnection::DEFAULT_ID,
                $url,
                $token,
                $ca !== null && trim($ca) !== '' ? $ca : null,
                timeout: Payload::int(config('client-area.engine_timeout', 30)),
                publicUrl: $publicUrl !== '' ? $publicUrl : null,
            );
        });

        // The Atarim settings the controller's collaboration link needs. They
        // live in the `settings` table, so the host binds them like the Engine
        // connection; `bind`, not `singleton`, so a changed setting is read on
        // the next resolution.
        $this->app->bind(AtarimSettings::class, fn (): AtarimSettings => new AtarimSettings(
            enabled: Atarim::isEnabled(),
            referralLink: Atarim::referralLink(),
        ));

        // The settings table and the language list for packages that read or
        // change them (the paid Admin Area, Community settings, Hub pairing).
        $this->app->bind(PanelSettings::class, PanelSettingsStore::class);
        $this->app->bind(PanelLanguages::class, PanelLanguageList::class);
        // The public origin of generated links: `userapp.url`, else `APP_URL`.
        $this->app->bind(PanelUrl::class, SettingsPanelUrl::class);
        // The server's IPv4 list for a project with none of its own: the cached
        // Engine system info, Community panel only. `scoped`: read once per request.
        $this->app->scoped(ServerIpv4Addresses::class, EngineServerIpv4Addresses::class);
        // The cached Engine system info, read again by a change of the sites base domain.
        $this->app->bind(EngineSystemInfoCache::class, EngineSystemInfo::class);

        // User creation shared by `users:create` and the Community first-run
        // wizard. `bind`, not `singleton`, so a write is never hidden behind a stale instance.
        $this->app->bind(FirstUserCreator::class, CreateUser::class);
        // The `/home` payload a package answers after signing a user in (the
        // paid sign-up).
        $this->app->bind(ClientAreaHome::class, HomePayloadForUser::class);
        // What a signed-in user must do first: change the password the admin
        // made them change, or set up the forced 2FA.
        $this->app->bind(UserActionGate::class, PendingUserActions::class);
        // `/home` `app.go_catalog`: paired with the Hub or licensed, the same
        // in every edition (each binds the Hub package's pairing and panel).
        $this->app->bind(GoCatalogAccess::class, HubGoCatalogAccess::class);
        // Which panel user a social login identity is: Community's single user.
        // `bindIf`, not `bind`: host providers register after package providers,
        // so a plain `bind` would replace a paid edition's resolver.
        $this->app->bindIf(SocialUserResolver::class, SingleUserSocialResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // When the mail manager is first resolved, not now: resolving it at
        // boot runs every package's mailer setup in every process, and the
        // Engine relay's reads the settings table, which `migrate` has not
        // created yet on a fresh install.
        $this->callAfterResolving(MailManager::class, static function (MailManager $manager): void {
            $manager->extend(LogSummaryTransport::NAME, static fn (array $config): LogSummaryTransport => new LogSummaryTransport(
                Log::channel(is_string($config['channel'] ?? null) ? $config['channel'] : null),
            ));
        });
        // A line for every message a mail server took (the queue workers' too).
        Event::listen(MessageSent::class, [LogSentMail::class, 'handle']);
        Event::listen(MessageSending::class, [PanelMessageId::class, 'handle']);

        // A numeric route id too large for an integer: 404, not a TypeError 500.
        Event::listen(RouteMatched::class, [OversizedRouteIds::class, 'handle']);

        // Mails have a queue and a worker of their own, so an unreachable mail server holds up no other job.
        $this->app->extend('queue.routes', static fn (): QueueRoutes => new MailQueueRoutes);
        // Broadcasts have a queue and a worker of their own, which waits for the websocket server.
        $this->callAfterResolving('queue.routes', static function (QueueRoutes $routes): void {
            BroadcastQueue::route($routes);
        });
        Event::listen(Looping::class, [BroadcastQueue::class, 'holdWhileUnreachable']);
        Event::listen(JobProcessing::class, [JobOfANewerRelease::class, 'handBack']);
        Event::listen(JobProcessing::class, [QueueJobOwners::class, 'record']);
        Event::listen([JobProcessed::class, JobFailed::class, JobReleasedAfterException::class], [QueueJobOwners::class, 'forget']);

        // The Engine's mail relay in every edition (a paid one sends through it
        // until the Admin Area has an email provider). When the mail manager is
        // first resolved, not now: the relay reads the settings table, which
        // `migrate` has not created yet on a fresh install.
        $this->callAfterResolving(MailManager::class, function (MailManager $manager): void {
            EngineMailRelay::register($manager);
            EngineMailRelay::apply($this->app);
        });

        // The single panel-user password policy. `uncompromised()`
        // calls the external HIBP API, so it is opt-in (never in tests).
        Password::defaults(fn (): Password => Password::min(8)
            ->max(255)
            ->letters()
            ->mixedCase()
            ->numbers()
            ->symbols()
            // bcrypt refuses a NUL byte with a ValueError; forms that hash a
            // policy-checked password answer a 422 on the password instead.
            // It also ignores every byte after the 72nd, so a longer password
            // would sign in with its first 72 bytes alone.
            ->rules(['not_regex:/\x00/', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > self::PASSWORD_MAX_BYTES) {
                    $fail(__('client-area::general.password_too_many_bytes', ['max' => self::PASSWORD_MAX_BYTES]));
                }
            }])
            ->when(
                (bool) config('auth.password_uncompromised'),
                fn (Password $rule): Password => $rule->uncompromised(),
            ));

        NotificationRetries::register();

        // The `engine-mcp-url` setting overrides the
        // MCP endpoint derived from `engine-api-url`. A fresh checkout boot (the
        // test suite, `php artisan` before the migration) has no settings table
        // yet, so the lookup is best-effort.
        try {
            if (Schema::hasTable('settings')) {
                $mcpUrl = Setting::get('engine-mcp-url');
                if ($mcpUrl !== null && $mcpUrl !== '') {
                    config(['client-area.mcp_url' => $mcpUrl]);
                }
            }
        } catch (\Throwable) {
            // The database is not ready yet; the setting is read on the next request.
        }
    }
}
