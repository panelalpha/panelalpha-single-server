<?php

namespace PanelAlpha\Community;

use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use PanelAlpha\ClientArea\Access\BootedEdition;
use PanelAlpha\ClientArea\Access\EditionMode;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\Contracts\BackupDestination;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\DefaultBackupSchedule;
use PanelAlpha\ClientArea\Contracts\HubLogin;
use PanelAlpha\ClientArea\Contracts\HubMonitoring;
use PanelAlpha\ClientArea\Contracts\HubPairingStatus;
use PanelAlpha\ClientArea\Contracts\McpAvailability;
use PanelAlpha\ClientArea\Contracts\SetupState;
use PanelAlpha\ClientArea\Contracts\TaskList;
use PanelAlpha\ClientArea\Contracts\UserApiGate;
use PanelAlpha\ClientArea\Contracts\UserApiSwitches;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Tasks\ProjectTaskList;
use PanelAlpha\ClientArea\UserApi\Tools\Engine\CdnGetTool;
use PanelAlpha\ClientArea\UserApi\Tools\Engine\CdnPurgeTool;
use PanelAlpha\ClientArea\UserApi\Tools\Engine\CdnSecurityLevelSetTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiRegistrar;
use PanelAlpha\Community\ApiAccess\ApiAccessSwitches;
use PanelAlpha\Community\Backups\SettingsBackupDestination;
use PanelAlpha\Community\Backups\SettingsDefaultBackupSchedule;
use PanelAlpha\Community\Console\HubClaimInstallCodeCommand;
use PanelAlpha\Community\Console\RetireEngineApiTokensCommand;
use PanelAlpha\Community\Http\Controllers\ApiAccessController;
use PanelAlpha\Community\Http\Controllers\NoInvitationsController;
use PanelAlpha\Community\Http\Controllers\NoSignUpController;
use PanelAlpha\Community\Http\Middleware\AuthenticatedOrSetupRequired;
use PanelAlpha\Community\Http\Middleware\SingleUserOnly;
use PanelAlpha\Community\Hub\CommunityHubMonitoring;
use PanelAlpha\Community\Hub\CommunityHubPanel;
use PanelAlpha\Community\Hub\PairedHubLogin;
use PanelAlpha\Community\Hub\PanelSettingsHubStore;
use PanelAlpha\Community\Hub\SingleUserHubPairingStatus;
use PanelAlpha\Community\Jobs\ApplyNewProjectBackupSchedules;
use PanelAlpha\Community\Jobs\DiscardUnusedBackupStores;
use PanelAlpha\Community\Mcp\Tools\FreeProjectMcpTools;
use PanelAlpha\Community\Mcp\Tools\Server\ServerEngineTools;
use PanelAlpha\Community\Mcp\Tools\ServerMcpTools;
use PanelAlpha\Community\Setup\SetupAlreadyDone;
use PanelAlpha\Community\Setup\SingleUserCommunityPanel;
use PanelAlpha\Community\Setup\UsersTableSetupState;
use PanelAlpha\Community\Tasks\EngineTaskList;
use PanelAlpha\Hub\Contracts\HubPanel;
use PanelAlpha\Hub\Contracts\HubSettings;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The Community panel: one user on one Engine, set up by its first sign-up.
 * It boots only with the Community edition ({@see BootedEdition}): a tree that
 * also has a paid edition's packages and boots that edition (`APP_EDITION`
 * unset or naming it) leaves this provider inert.
 */
class CommunityServiceProvider extends ServiceProvider
{
    /** The paid edition's invitation route controller, which `/accept-invitation` is when it is installed. */
    private const string PAID_ACCEPT_INVITATION = 'PanelAlpha\\EditionPro\\Http\\Controllers\\AcceptInvitationController';

    /** Hub status reads a signed-in user (or a guest's address) may make a minute. */
    public const int HUB_STATUS_PER_MINUTE = 240;

    /** Settings, backups, backup key and API access reads a signed-in user (or a guest's address) may make a minute. */
    public const int SETTINGS_READS_PER_MINUTE = 120;

    /** Their writes a minute: a separate budget from the reads. */
    public const int SETTINGS_WRITES_PER_MINUTE = 30;

    /** Connect AI's token dialog's read of the API access answer (`GET /api/connect-ai/api-access`). */
    public const string CONNECT_AI_API_ACCESS_ROUTE = 'community.connect_ai.api_access.show';

    public function register(): void
    {
        if (! BootedEdition::boots(EditionMode::COMMUNITY)) {
            return;
        }

        $this->mergeConfigFrom(__DIR__.'/../config/community.php', 'community');

        // `bind`, not `singleton`: the answer changes once the first user exists.
        // `bind`, not `bindIf`: it replaces the controller's NoSetupRequired
        // default (only the Community deployment installs this package).
        $this->app->bind(SetupState::class, UsersTableSetupState::class);
        // The Client Area shows the Community pages and no Admin Area link (`app.community_panel`).
        $this->app->bind(CommunityPanel::class, SingleUserCommunityPanel::class);
        // "Sign in with PanelAlpha" on the Client Area login page (`app.hub_login`).
        $this->app->bind(HubLogin::class, PairedHubLogin::class);
        // The Community menu reminder to pair with PanelAlpha Hub (`app.hub_paired`).
        $this->app->bind(HubPairingStatus::class, SingleUserHubPairingStatus::class);
        // PanelAlpha Hub (panelalpha/hub): the pairing lives in the `settings`
        // table, and the panel reports itself as `single-server-community`.
        $this->app->bind(HubSettings::class, PanelSettingsHubStore::class);
        $this->app->bind(HubPanel::class, CommunityHubPanel::class);
        // The Client Area's Hub monitoring events go to the Hub package's outbox while paired.
        $this->app->bind(HubMonitoring::class, CommunityHubMonitoring::class);
        // The store and retention come from Settings; `bind` replaces the controller's `bindIf` default.
        $this->app->bind(BackupDestination::class, SettingsBackupDestination::class);
        // A project without a schedule starts from the Settings hour and its own minute.
        $this->app->bind(DefaultBackupSchedule::class, SettingsDefaultBackupSchedule::class);
        // `<panel>/mcp`, OAuth connections included (client-area), is on
        // until the owner turns it off; so is REST with a key on `<panel>/api`.
        $this->app->bind(McpAvailability::class, ApiAccessSwitches::class);
        $this->app->bind(UserApiGate::class, ApiAccessSwitches::class);
        $this->app->bind(UserApiSwitches::class, ApiAccessSwitches::class);
    }

    public function boot(): void
    {
        if (! BootedEdition::boots(EditionMode::COMMUNITY)) {
            return;
        }

        $this->registerMcpTools();
        $this->registerRateLimiters();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // The Tasks view: the owner's whole Engine list; outside single-user mode
        // (an edition that replaced the single-user contracts) the user's own projects'.
        $this->app->bind(TaskList::class, static fn (Application $app): TaskList => SingleUserMode::active($app)
            ? $app->make(EngineTaskList::class)
            : $app->make(ProjectTaskList::class));

        $this->registerRoutes();
        $this->registerSetupDoubleSubmitAnswer();
        // The owner's REST and MCP keys, as in the paid editions.
        UserApiRegistrar::register();

        // The installer's Hub code, claimed once by the entrypoint at the first boot.
        $this->commands([HubClaimInstallCodeCommand::class, RetireEngineApiTokensCommand::class]);

        // A name (the overlap mutex is derived from it) and `withoutOverlapping()`.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(new ApplyNewProjectBackupSchedules)->everyMinute()->name('community:new-project-backups')->withoutOverlapping();
            $schedule->job(new DiscardUnusedBackupStores)->hourly()->name('community:discard-unused-backup-stores')->withoutOverlapping();
            // A demo panel deletes no Engine token ({@see DemoMode}).
            $schedule->command(RetireEngineApiTokensCommand::NAME)->hourly()->name('community:retire-engine-api-tokens')->withoutOverlapping()
                ->skip(static fn (): bool => DemoMode::on());
        });
    }

    /**
     * The Community tools in the panel's MCP catalogue, and the routes that
     * stay out of it.
     */
    private function registerMcpTools(): void
    {
        $catalogue = $this->app->make(McpToolCatalogue::class);

        // The switches that govern the owner's keys are the owner's to manage
        // in the browser, never through a key.
        $catalogue->exclude(array_fill_keys([
            'community.api_access.show',
            'community.api_access.update',
            self::CONNECT_AI_API_ACCESS_ROUTE,
        ], McpToolCatalogue::OWN_KEYS));
        $catalogue->exclude([
            'community.tasks.logs' => 'The Tasks page\'s open row; a task\'s log is the task_log_list tool of its project.',
        ]);
        $catalogue->exclude([
            'community.hub.disconnect' => 'Linking the panel to PanelAlpha, and unlinking it, is the owner\'s decision in the browser, as the PanelAlpha sign-in is.',
        ]);
        // The backup key itself never passes through a key or an assistant:
        // pasting one in, reading it out and removing one are the owner's, in
        // the browser. Its state, enabling, rotating and synchronising are tools.
        $catalogue->exclude(array_fill_keys([
            'community.backup_key.import',
            'community.backup_key.export',
            'community.backup_key.forget',
        ], 'The backup key itself is handled by the owner in the browser, never through a key.'));
        $catalogue->register(...ServerMcpTools::TOOLS, ...FreeProjectMcpTools::TOOLS, ...ServerEngineTools::TOOLS);
        // A domain's Cloudflare CDN is a paid edition's.
        $catalogue->withdraw(CdnGetTool::NAME, CdnPurgeTool::NAME, CdnSecurityLevelSetTool::NAME);
    }

    /**
     * A double-submitted setup form: the first request's login replaces the
     * session the others carry, so their CSRF check fails with a 419 although
     * the setup is done. They get the 409 a later submit gets.
     */
    private function registerSetupDoubleSubmitAnswer(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if (! $handler instanceof Handler) {
                return;
            }
            $handler->renderable(static function (HttpException $e, Request $request): ?JsonResponse {
                if (! $e->getPrevious() instanceof TokenMismatchException || ! $request->routeIs('community.setup.store')) {
                    return null;
                }
                $state = app(SetupState::class);
                if ($state->required() || $state->blocked()) {
                    return null;
                }

                return new JsonResponse(['message' => (new SetupAlreadyDone)->getMessage()], 409);
            });
        });
    }

    private function registerRateLimiters(): void
    {
        RateLimiter::for('community.setup', fn (Request $request) => Limit::perMinute(5)->by((string) $request->ip()));
        RateLimiter::for('community.hub', self::perUser(30));
        // `GET /api/community/hub`: one read of stored settings per page load of each open tab.
        RateLimiter::for('community.hub-status', self::perUser(self::HUB_STATUS_PER_MINUTE));

        // Each start is an outbound Hub call; a guest (the setup wizard) gets the setup form's limit.
        RateLimiter::for('community.hub-start', fn (Request $request): Limit => $request->user() === null
            ? Limit::perMinute(5)->by((string) $request->ip())
            : Limit::none());

        // Settings, backups, backup key and API access: one page load reads 4-5 of them, so reads have their own
        // budget and a second open tab gets no 429s; the writes keep theirs.
        RateLimiter::for('community.settings', static function (Request $request): Limit {
            $read = $request->isMethodSafe();
            $limit = self::perUser($read ? self::SETTINGS_READS_PER_MINUTE : self::SETTINGS_WRITES_PER_MINUTE)($request);

            return $limit->by(($read ? 'read|' : 'write|').$limit->key);
        });
        RateLimiter::for('community.tasks', self::perUser(120));
        // Each start is an outbound Hub call that names this server.
        RateLimiter::for('community.upgrade', self::perUser(5));
        // Each switch restarts the panel into another image.
        RateLimiter::for('community.panel-edition', self::perUser(5));

        // Per route and IP: a guest has no user to count by.
        RateLimiter::for('community.hub-login', function (Request $request): Limit {
            $route = $request->route();

            return Limit::perMinute(30)->by(($route instanceof RoutingRoute ? (string) $route->getName() : '').'|'.(string) $request->ip());
        });
    }

    /**
     * A limit per signed-in user, or per IP address for a guest.
     *
     * @return Closure(Request): Limit
     */
    private static function perUser(int $perMinute): Closure
    {
        return static function (Request $request) use ($perMinute): Limit {
            /** @var int|string|null $id */
            $id = $request->user()?->getAuthIdentifier();

            return Limit::perMinute($perMinute)->by($id !== null ? (string) $id : (string) $request->ip());
        };
    }

    /**
     * The Community panel's `/api` routes: Hub login, the first-run setup, the Hub
     * pairing, the upgrade link, settings, backups, tasks and API access (the
     * Go catalog is the Hub package's, `/api/go`).
     */
    private function registerRoutes(): void
    {
        // Signed in, or a guest while the first-run setup is required (Connect setup); `disconnect` keeps `auth`.
        Route::aliasMiddleware('community.hub-access', AuthenticatedOrSetupRequired::class);
        Route::aliasMiddleware('community.single-user', SingleUserOnly::class);

        // Guest "Sign in with PanelAlpha" (contract 2.1-2.3).
        Route::prefix('api')->middleware(['api', 'throttle:community.hub-login'])->group(function (): void {
            require __DIR__.'/../routes/hub-login.php';
        });

        // `api` gives the endpoint a session and CSRF; no `auth`, the caller is a guest.
        Route::prefix('api')->middleware(['api', 'throttle:community.setup'])->group(function (): void {
            require __DIR__.'/../routes/setup.php';
        });

        // Invitations are the paid edition's; without it `/accept-invite` gets the 422 of an unknown invitation, not a 404.
        if (! class_exists(self::PAID_ACCEPT_INVITATION)) {
            Route::prefix('api')->middleware(['api', 'throttle:login'])->group(function (): void {
                Route::post('/accept-invitation', NoInvitationsController::class)->name('community.accept_invitation');
            });
        }

        // Sign-up is the paid edition's, whose Admin Area package does not boot
        // with this one; Community refuses it with the one-client 409.
        Route::prefix('api')->middleware(['api', 'throttle:login'])->group(function (): void {
            Route::post('/register', NoSignUpController::class)->name('community.register');
            Route::post('/verify-code', NoSignUpController::class)->name('community.register_verify_code');
            Route::post('/resend-code', NoSignUpController::class)->name('community.register_resend_code');
        });

        // Each route names its limit (routes/hub.php): the status read is not counted with the pairing actions.
        Route::prefix('api/community/hub')->middleware(['api'])->group(function (): void {
            require __DIR__.'/../routes/hub.php';
        });

        // "Upgrade Now": a link to the Hub's upgrade page (hub-connect-contract.md §11).
        Route::prefix('api/community/upgrade')->middleware(['api', 'auth', 'user-action', 'throttle:community.upgrade'])->group(function (): void {
            require __DIR__.'/../routes/upgrade.php';
        });

        Route::prefix('api/community/settings')->middleware(['api', 'auth', 'throttle:community.settings', 'community.single-user'])->group(function (): void {
            require __DIR__.'/../routes/settings.php';
        });

        Route::prefix('api/community/backups')->middleware(['api', 'auth', 'throttle:community.settings', 'community.single-user'])->group(function (): void {
            require __DIR__.'/../routes/backups.php';
        });

        // The owner switches the panel's image to a paid edition through its Engine.
        Route::prefix('api/community/panel-edition')->middleware(['api', 'auth', 'community.single-user', 'throttle:community.settings'])->group(function (): void {
            require __DIR__.'/../routes/panel-edition.php';
        });

        // Settings > Backup key (the owner's; the paid editions have it in the Admin Area).
        Route::prefix('api/community/backup-key')->middleware(['api', 'auth', 'community.single-user', 'throttle:community.settings'])->group(function (): void {
            require __DIR__.'/../routes/backup-key.php';
        });

        // The Tasks view of every edition: the owner's whole Engine list, or the user's own projects' tasks.
        Route::prefix('api/community/tasks')->middleware(['api', 'auth', 'user-action', 'throttle:community.tasks'])->group(function (): void {
            require __DIR__.'/../routes/tasks.php';
        });

        // API access: the REST API and MCP switches (the keys are the user API's, `/api/user-api/*`).
        // The switches are the owner's; the read is also Connect AI's command choice (`connect-ai.commands`).
        Route::prefix('api/community')->middleware(['api', 'auth', 'user-action', 'throttle:community.settings'])->group(function (): void {
            require __DIR__.'/../routes/api-access.php';
        });
        // The token dialog reads the same answer at the address every edition serves
        // (a paid edition has no `/api/community/*`).
        Route::prefix('api/connect-ai')->middleware(['api', 'auth', 'user-action', 'throttle:community.settings'])->group(function (): void {
            Route::get('/api-access', [ApiAccessController::class, 'show'])
                ->middleware('connect-ai.commands')
                ->name(self::CONNECT_AI_API_ACCESS_ROUTE);
        });
    }
}
