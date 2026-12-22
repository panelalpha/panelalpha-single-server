<?php

namespace PanelAlpha\ClientArea;

use PanelAlpha\ClientArea\Access\EditionMode;
use PanelAlpha\ClientArea\Access\BootedEdition;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Http\Middleware\ConnectAiCommandChoice;
use PanelAlpha\ClientArea\Http\Controllers\ApiAccessController;
use PanelAlpha\ClientArea\Http\Controllers\TasksController;
use PanelAlpha\ClientArea\Settings\PanelAddressMove;
use PanelAlpha\ClientArea\Tasks\ProjectTaskList;
use PanelAlpha\ClientArea\Contracts\TaskList;
use PanelAlpha\ClientArea\Contracts\AdminSetup;
use PanelAlpha\ClientArea\Contracts\SetupState;
use PanelAlpha\ClientArea\Contracts\ClientAccounts;
use PanelAlpha\ClientArea\Access\EveryUserIsAClient;
use PanelAlpha\ClientArea\Access\NoServiceStatusGate;
use PanelAlpha\ClientArea\Access\NoServiceReadGate;
use PanelAlpha\ClientArea\Access\NoAdminSetup;
use PanelAlpha\ClientArea\Access\NoSetupRequired;
use PanelAlpha\ClientArea\Access\NoUserActionGate;
use PanelAlpha\ClientArea\Access\CommunityCapabilities;
use PanelAlpha\ClientArea\Access\DefaultPanelEdition;
use PanelAlpha\ClientArea\Access\DefaultRunningEdition;
use PanelAlpha\ClientArea\Access\NoCommunityPanel;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\PreCreatedSites;
use PanelAlpha\ClientArea\Contracts\CrossServerBackups;
use PanelAlpha\ClientArea\Contracts\EngineAliases;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Contracts\RunningEdition;
use PanelAlpha\ClientArea\Contracts\HubLogin;
use PanelAlpha\ClientArea\Contracts\HubMonitoring;
use PanelAlpha\ClientArea\Contracts\HubPairingStatus;
use PanelAlpha\ClientArea\Contracts\GoCatalogAccess;
use PanelAlpha\ClientArea\Access\NoHubLogin;
use PanelAlpha\ClientArea\Access\NoHubMonitoring;
use PanelAlpha\ClientArea\Access\NoHubPairingStatus;
use PanelAlpha\ClientArea\Access\NoGoCatalogAccess;
use PanelAlpha\ClientArea\Contracts\WordPressInstallDefaults;
use PanelAlpha\ClientArea\Contracts\WordPressBlacklist;
use PanelAlpha\ClientArea\Contracts\WordPressSsoRestriction;
use PanelAlpha\ClientArea\Access\UnrestrictedWordPressSso;
use PanelAlpha\ClientArea\Contracts\ProjectActorRoles;
use PanelAlpha\ClientArea\Contracts\ProjectSharing;
use PanelAlpha\ClientArea\Contracts\OnboardingSharing;
use PanelAlpha\ClientArea\Access\CommunityPlanFeatures;
use PanelAlpha\ClientArea\Access\NoOnboardingSharing;
use PanelAlpha\ClientArea\Contracts\ProjectFeaturedItems;
use PanelAlpha\ClientArea\Contracts\ProjectLimits;
use PanelAlpha\ClientArea\Limits\EngineProjectLimits;
use PanelAlpha\ClientArea\Support\NoProjectFeaturedItems;
use PanelAlpha\ClientArea\Access\SingleUserActorRoles;
use PanelAlpha\ClientArea\Access\SingleUserProjectSharing;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use PanelAlpha\ClientArea\Access\SingleOwnerApplicationRepository;
use PanelAlpha\ClientArea\Access\SingleServiceDirectory;
use PanelAlpha\ClientArea\Access\OnlyUserIsDefault;
use PanelAlpha\ClientArea\Access\SingleUserAccessResolver;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\BackupKey\BackupKeys;
use PanelAlpha\ClientArea\Console\CachePageSpeedCommand;
use PanelAlpha\ClientArea\Console\McpAdoptTokenCommand;
use PanelAlpha\ClientArea\Console\OpenApiExportCommand;
use PanelAlpha\ClientArea\Console\SyncBackupKeyCommand;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ActingAdmin;
use PanelAlpha\ClientArea\Contracts\ClientAreaSignOut;
use PanelAlpha\ClientArea\Contracts\LicenceKeyCheck;
use PanelAlpha\ClientArea\Contracts\GeneratedPasswords;
use PanelAlpha\ClientArea\Contracts\LoginPasswordSetup;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\ClientArea\Contracts\AtarimSettings;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\EngineClient\Contracts\BackupKeySupplier;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\ClientArea\Contracts\HomeAdminBlock;
use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\HomeBillingFlags;
use PanelAlpha\ClientArea\Contracts\DiskLimitAdminAlerts;
use PanelAlpha\ClientArea\Contracts\HomeResellerBranding;
use PanelAlpha\ClientArea\Contracts\HostResellerBranding;
use PanelAlpha\ClientArea\DiskLimits\DiskLimitEnforcer;
use PanelAlpha\ClientArea\DiskLimits\NoDiskLimitAdminAlerts;
use PanelAlpha\ClientArea\Contracts\LicenceProjectLimit;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use PanelAlpha\ClientArea\Contracts\MirrorDeletionScope;
use PanelAlpha\ClientArea\Contracts\ServerIpv4Addresses;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\SingleServerDefaultUser;
use PanelAlpha\ClientArea\Contracts\ExistingDnsZones;
use PanelAlpha\ClientArea\Contracts\ServiceDnsEmail;
use PanelAlpha\ClientArea\Contracts\ServiceEmailUsage;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Contracts\OnboardingTemplate;
use PanelAlpha\ClientArea\Contracts\NewProjectEngine;
use PanelAlpha\ClientArea\Contracts\NotificationTemplates;
use PanelAlpha\ClientArea\Contracts\DefaultBackupSchedule;
use PanelAlpha\ClientArea\Contracts\DiagnosticMode;
use PanelAlpha\ClientArea\Contracts\SslOrderStatuses;
use PanelAlpha\ClientArea\Contracts\VisitorStatistics;
use PanelAlpha\ClientArea\Contracts\SocialLoginCredentials;
use PanelAlpha\ClientArea\Contracts\BackupDestination;
use PanelAlpha\ClientArea\Contracts\ReportProviderTag;
use PanelAlpha\ClientArea\Contracts\ServerBackupSystems;
use PanelAlpha\ClientArea\Contracts\ServerTextForClients;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Hosting\EngineBackupSystems;
use PanelAlpha\ClientArea\Hosting\EngineServerTypes;
use PanelAlpha\ClientArea\Contracts\BackupLimits;
use PanelAlpha\ClientArea\Contracts\PrimaryDomainSwitcher;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Contracts\ServiceReadGate;
use PanelAlpha\ClientArea\Contracts\StagingRetrier;
use PanelAlpha\ClientArea\Contracts\GoogleAnalyticsStatus;
use PanelAlpha\ClientArea\Contracts\UncompletedImports;
use PanelAlpha\EngineClient\SingleEngineResolver;
use PanelAlpha\EngineClient\EngineWriteGuard;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\EngineProjectsSynced;
use PanelAlpha\ClientArea\Hub\RecordHubAppChanges;
use PanelAlpha\ClientArea\Hub\RecordHubAppNotifications;
use PanelAlpha\ClientArea\Events\ProjectDomainChanged;
use PanelAlpha\ClientArea\Events\ProjectDomainDeleted;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use PanelAlpha\ClientArea\Events\ProjectMirrored;
use PanelAlpha\ClientArea\Events\ProjectsUnmirrored;
use PanelAlpha\ClientArea\Hosting\DnsHostGuard;
use PanelAlpha\ClientArea\Hosting\DomainProbe;
use PanelAlpha\ClientArea\Hosting\DnsHostResolver;
use PanelAlpha\ClientArea\Hosting\HostGuard;
use PanelAlpha\ClientArea\Hosting\HostResolver;
use PanelAlpha\ClientArea\Hosting\PinnedProbe;
use PanelAlpha\ClientArea\Hosting\SslProbe;
use PanelAlpha\ClientArea\Hosting\FirstEngineBackupContainer;
use PanelAlpha\ClientArea\Hosting\EnginePrimaryDomainSwitch;
use PanelAlpha\ClientArea\Http\ClientAreaRoutes;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use PanelAlpha\ClientArea\Http\Middleware\EnsureApplicationPrivilege;
use PanelAlpha\ClientArea\Http\Middleware\EnsureUserPrivilege;
use PanelAlpha\ClientArea\Http\Middleware\LogActivity;
use PanelAlpha\ClientArea\Http\Middleware\EnsureEnvFileConfirmed;
use PanelAlpha\ClientArea\Http\Middleware\LogSecretReveal;
use PanelAlpha\ClientArea\Http\Middleware\RefuseInDemo;
use PanelAlpha\ClientArea\Http\Middleware\RefusePendingUserAction;
use PanelAlpha\ClientArea\Listeners\PruneDeletedProjectScopes;
use PanelAlpha\ClientArea\Listeners\QueueMissingSourceDetails;
use PanelAlpha\ClientArea\Listeners\QueueMissingWordPressDetails;
use PanelAlpha\ClientArea\Listeners\QueueProjectScreenshot;
use PanelAlpha\ClientArea\Listeners\SearchReplaceOnDomainChange;
use PanelAlpha\ClientArea\Listeners\ForgetSslCheckOnDomainChange;
use PanelAlpha\ClientArea\Listeners\SendApplicationNotification;
use PanelAlpha\ClientArea\Listeners\SyncMcpScopes;
use PanelAlpha\ClientArea\Mcp\McpGate;
use PanelAlpha\ClientArea\Mcp\McpTurnedOff;
use PanelAlpha\ClientArea\Jobs\Application\NotifyAutomaticBackupsJob;
use PanelAlpha\ClientArea\Jobs\Git\FollowGitHookDeploysJob;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\GitOperation;
use PanelAlpha\ClientArea\Onboarding\WordPressOrg;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Notifications\ApplicationNotifier;
use PanelAlpha\ClientArea\Projects\KeptBackups;
use PanelAlpha\ClientArea\Projects\ClassicOnboardingGitAttacher;
use PanelAlpha\ClientArea\Projects\GitAutoDeployHooks;
use PanelAlpha\ClientArea\Projects\GitAutoDeployService;
use PanelAlpha\ClientArea\Projects\GitOperationRecorder;
use PanelAlpha\ClientArea\Projects\GitSourceAttacher;
use PanelAlpha\ClientArea\Projects\NoPreCreatedSites;
use PanelAlpha\ClientArea\Projects\DeleteAndRecreateStagingRetrier;
use PanelAlpha\ClientArea\Projects\GitOperationLog;
use PanelAlpha\ClientArea\Provisioning\ServiceEngine;
use PanelAlpha\ClientArea\Provisioning\SingleEngineProvisioner;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Contracts\McpAvailability;
use PanelAlpha\ClientArea\Mcp\McpAlwaysAvailable;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Contracts\UserActionGate;
use PanelAlpha\ClientArea\Contracts\UserApiGate;
use PanelAlpha\ClientArea\Contracts\UserApiSwitches;
use PanelAlpha\ClientArea\UserApi\OpenUserApiGate;
use PanelAlpha\ClientArea\UserApi\UserApiSwitchesOn;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PanelAlpha\ClientArea\Access\CommunityOwnerApiPolicy;
use PanelAlpha\ClientArea\Http\Middleware\McpOAuthBearer;
use PanelAlpha\ClientArea\Http\Middleware\McpOAuthClientNamePolicy;
use PanelAlpha\ClientArea\Http\Middleware\McpOAuthRedirectPolicy;
use PanelAlpha\ClientArea\Http\Middleware\OAuthApproveNeedsChoice;
use PanelAlpha\ClientArea\Http\Middleware\OAuthDenyForgetsChoice;
use PanelAlpha\ClientArea\Http\Middleware\OAuthGuestToSignIn;
use PanelAlpha\ClientArea\Http\Middleware\OAuthPkceS256Only;
use PanelAlpha\ClientArea\Http\Middleware\SecureSessionCookie;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthTokens;
use PanelAlpha\ClientArea\McpOAuth\PassportKeys;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthAuthCodeRepository;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthScopeRepository;
use PanelAlpha\ClientArea\McpOAuth\RotatingRefreshTokenRepository;
use PanelAlpha\ClientArea\UserApi\McpRouter;
use PanelAlpha\ClientArea\UserApi\UserApiActivity;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\VerbatimServerText;
use Carbon\CarbonInterval;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel as FoundationHttpKernel;
use Illuminate\Http\RedirectResponse;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Bridge\AuthCodeRepository as PassportAuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository as PassportRefreshTokenRepository;
use Laravel\Passport\Bridge\ScopeRepository as PassportScopeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use PanelAlpha\ClientArea\Support\EndClientAreaSession;
use PanelAlpha\ClientArea\Support\NoActingAdmin;
use PanelAlpha\ClientArea\Support\NoLicenceKeyCheck;
use PanelAlpha\ClientArea\Support\NoCrossServerBackups;
use PanelAlpha\ClientArea\Support\NoEngineAliases;
use PanelAlpha\ClientArea\Support\NoGeneratedPasswords;
use PanelAlpha\ClientArea\Support\NoLoginPasswordSetup;
use PanelAlpha\ClientArea\Support\NoHomeAdminBlock;
use PanelAlpha\ClientArea\Support\NoHomeBillingFlags;
use PanelAlpha\ClientArea\Support\NoHomeResellerBranding;
use PanelAlpha\ClientArea\Support\NoHostResellerBranding;
use PanelAlpha\ClientArea\Support\NoServerIpv4Addresses;
use PanelAlpha\ClientArea\Support\NoExistingDnsZones;
use PanelAlpha\ClientArea\Support\NoServiceDnsEmail;
use PanelAlpha\ClientArea\Support\NoServiceEmailUsage;
use PanelAlpha\ClientArea\Support\SimpleServiceOnboarding;
use PanelAlpha\ClientArea\Support\FormWordPressInstallDefaults;
use PanelAlpha\ClientArea\Support\NoWordPressBlacklist;
use PanelAlpha\ClientArea\Support\NoOnboardingTemplate;
use PanelAlpha\ClientArea\Support\NoLicenceProjectLimit;
use PanelAlpha\ClientArea\Support\NoNotificationTemplates;
use PanelAlpha\ClientArea\Support\NoBackupLimits;
use PanelAlpha\ClientArea\Support\NoDefaultBackupSchedule;
use PanelAlpha\ClientArea\UserApi\BackingTokens;
use PanelAlpha\ClientArea\Support\NoDiagnosticMode;
use PanelAlpha\ClientArea\Support\NoSslOrderStatuses;
use PanelAlpha\ClientArea\Support\NoVisitorStatistics;
use PanelAlpha\ClientArea\Support\NoSocialLoginCredentials;
use PanelAlpha\ClientArea\Support\NoGoogleAnalyticsStatus;
use PanelAlpha\ClientArea\Support\NoUncompletedImports;
use PanelAlpha\ClientArea\Support\NoReportProviderTag;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\ClientArea\Sync\PerformanceScoreBackfill;
use PanelAlpha\ClientArea\Sync\ReplacingMarkerDeletionScope;
use PanelAlpha\ClientArea\Sync\ThumbnailRetry;
use Symfony\Component\HttpFoundation\Response;

/**
 * Edition-agnostic wiring. The four contracts default to the Community answers –
 * one user, one Engine – bound with `bindIf()`, so an edition package (Pro,
 * Multi) that binds a contract with `singleton()` replaces the default
 * whatever the provider order. Replacing only some of the single-user answers
 * fails the boot ({@see SingleUserMode}).
 */
class ClientAreaServiceProvider extends ServiceProvider
{
    /** The API access answer of a panel with several users (`GET /api/connect-ai/api-access`). */
    public const string API_ACCESS_ROUTE = 'client-area.api_access.show';

    public function register(): void
    {
        // The controller's settings (`client-area`).
        $this->mergeConfigFrom(__DIR__.'/../config/client-area.php', 'client-area');

        // `/mcp` OAuth is the authorization code grant only ({@see registerMcpOAuth()}):
        // the device grant has no views. Set in register, before Passport's
        // boot registers its routes.
        Passport::$deviceCodeGrantEnabled = false;
        // The refresh grant's rotation revokes the old token atomically, so two
        // requests with one refresh token cannot both get a new pair.
        $this->app->bind(PassportRefreshTokenRepository::class, RotatingRefreshTokenRepository::class);
        $this->app->bind(PassportAuthCodeRepository::class, McpOAuthAuthCodeRepository::class);
        $this->app->bind(PassportScopeRepository::class, McpOAuthScopeRepository::class);

        // A demo panel only reads its Engines: the Engine client refuses every
        // request that would change one ({@see DemoMode}).
        $this->app->singleton(EngineWriteGuard::class, static fn (): EngineWriteGuard => DemoMode::engineGuard());
        // The panel keeps the Engines' backup key: an Engine that refuses a
        // restore for lack of it is given the key and asked once more.
        $this->app->bind(BackupKeySupplier::class, BackupKeys::class);

        // The four edition questions default to Community: one
        // Engine, one user who owns every project on it. `bindIf()` keeps an
        // edition's binding whichever provider registers first, and a later
        // `singleton()` replaces this one; `shared` keeps the singleton
        // lifetime the Community edition package bound them with.
        // `/home` asks every edition; only the Community package has a first-run wizard.
        $this->app->bindIf(SetupState::class, NoSetupRequired::class);
        $this->app->bindIf(AdminSetup::class, NoAdminSetup::class);
        $this->app->bindIf(CommunityPanel::class, NoCommunityPanel::class);
        // The edition `/home` names (`app.edition`): Community
        // for the Community panel; the paid Admin Area binds the licence's.
        $this->app->bindIf(PanelEdition::class, DefaultPanelEdition::class);
        // The edition it runs (`/home` `app.edition`): the same one without a
        // licence; the paid Admin Area binds the licence's.
        $this->app->bindIf(RunningEdition::class, DefaultRunningEdition::class);
        // What the Client Area offers (`/home` `app.capabilities`): the Community
        // panel's map; an edition with several users binds its own.
        $this->app->bindIf(ClientAreaCapabilities::class, CommunityCapabilities::class);
        $this->app->bindIf(HubLogin::class, NoHubLogin::class);
        $this->app->bindIf(HubPairingStatus::class, NoHubPairingStatus::class);
        // The Hub's monitoring events: a product that reports to the Hub binds its outbox.
        $this->app->bindIf(HubMonitoring::class, NoHubMonitoring::class);
        // `/home` `app.go_catalog`: the host binds the Hub's answer.
        $this->app->bindIf(GoCatalogAccess::class, NoGoCatalogAccess::class);
        $this->app->bindIf(WordPressSsoRestriction::class, UnrestrictedWordPressSso::class);
        // `<panel>/mcp` is on; Community binds the owner's switch.
        $this->app->bindIf(McpAvailability::class, McpAlwaysAvailable::class);
        $this->app->bindIf(UserApiPolicy::class, CommunityOwnerApiPolicy::class);
        // The admin's API switches and allowlists: none in Community; the paid
        // Admin Area binds its settings.
        $this->app->bindIf(UserApiGate::class, OpenUserApiGate::class);
        // The status's switches beside the policy: none here; Community binds the owner's.
        $this->app->bindIf(UserApiSwitches::class, UserApiSwitchesOn::class);
        // No services to suspend in Community; edition-pro binds the
        // service's status.
        $this->app->bindIf(ServiceStatusGate::class, NoServiceStatusGate::class);
        // Reads of a suspended or cancelled service's projects: none refused in Community.
        $this->app->bindIf(ServiceReadGate::class, NoServiceReadGate::class);
        // Nobody is held by default; the host binds its user model's answer.
        $this->app->bindIf(UserActionGate::class, NoUserActionGate::class);
        // The project payload's owner and shares: nobody else's
        // in Community; edition-pro binds its `application_access` answer.
        $this->app->bindIf(ProjectSharing::class, SingleUserProjectSharing::class);
        // Who the people in a project's log are to it; edition-pro reads its shares.
        $this->app->bindIf(ProjectActorRoles::class, SingleUserActorRoles::class);
        // The onboarding's `shared_access`: ignored in Community; edition-pro
        // binds its sharing service.
        $this->app->bindIf(OnboardingSharing::class, NoOnboardingSharing::class);
        $this->app->bindIf(EngineResolver::class, SingleEngineResolver::class, shared: true);
        $this->app->bindIf(ApplicationRepository::class, SingleOwnerApplicationRepository::class, shared: true);
        // The Tasks view's list: the tasks of the user's own projects; the Community package binds its owner's Engine list.
        $this->app->bindIf(TaskList::class, ProjectTaskList::class);
        $this->app->bindIf(AccessResolver::class, SingleUserAccessResolver::class, shared: true);
        $this->app->bindIf(ApplicationProvisioner::class, SingleEngineProvisioner::class, shared: true);
        $this->app->bindIf(NewProjectEngine::class, ServiceEngine::class);

        // The plan and its features: Community here; the paid edition binds the
        // licence's plan.
        $this->app->bindIf(PlanFeatures::class, CommunityPlanFeatures::class, shared: true);

        // Which accounts take the one place of a single-client plan
        // (`Access\ClientLimit`): every user here; the paid Admin Area leaves
        // out its archive and the resellers' sub-users.
        $this->app->bindIf(ClientAccounts::class, EveryUserIsAClient::class);

        // The hosting services: Community's one
        // virtual service; a paid edition binds its `services` table.
        $this->app->bindIf(ServiceDirectory::class, SingleServiceDirectory::class, shared: true);

        // The server's IPv4 list for a project without its own (the host binds
        // its cached Engine system info).
        $this->app->bindIf(ServerIpv4Addresses::class, NoServerIpv4Addresses::class);

        // The `/home` admin block (none in Community; the paid Admin Area binds
        // its "login as user" session).
        $this->app->bindIf(HomeAdminBlock::class, NoHomeAdminBlock::class);

        // `/home` `user.is_ss_default`: Community's one user; edition-pro binds
        // the default user's flag (false in Multi).
        $this->app->bindIf(SingleServerDefaultUser::class, OnlyUserIsDefault::class);

        // Who acts on a logged request (always the user in Community;
        // the paid Admin Area binds its "login as user" session mark).
        $this->app->bindIf(ActingAdmin::class, NoActingAdmin::class);

        // Log Out ends the whole session (the paid Admin Area keeps its admin
        // signed in after "login as user").
        $this->app->bindIf(ClientAreaSignOut::class, EndClientAreaSession::class);

        // `license:use-key` asks nobody (a paid build's edition-guard asks the
        // licence server).
        $this->app->bindIf(LicenceKeyCheck::class, NoLicenceKeyCheck::class);

        // The login's set-password step (none in Community; the paid
        // Admin Area binds the sign-up's code flow).
        $this->app->bindIf(LoginPasswordSetup::class, NoLoginPasswordSetup::class);

        // Whether an account's password was generated by the panel (never,
        // unless the host says so: a Hub-created user, CreateUser.php).
        $this->app->bindIf(GeneratedPasswords::class, NoGeneratedPasswords::class);

        // The `/home` billing and sign-up flags (none in Community;
        // the paid Admin Area binds its background-billing settings).
        $this->app->bindIf(HomeBillingFlags::class, NoHomeBillingFlags::class);

        // A reseller's branding and `reseller_settings` in `/home` (none in
        // Community; the paid Admin Area binds the reseller area's).
        $this->app->bindIf(HomeResellerBranding::class, NoHomeResellerBranding::class);
        $this->app->bindIf(HostResellerBranding::class, NoHostResellerBranding::class);
        // Who else hears of a project over its disk limit: nobody in Community
        // (its one user hears it as the project's user); a paid Admin Area binds its admins.
        $this->app->bindIf(DiskLimitAdminAlerts::class, NoDiskLimitAdminAlerts::class);

        // A service's onboarding from its plan: the `/home` wizard keys, the
        // install's mode and the theme browser's blacklist (the
        // simple onboarding in Community; the paid Admin Area binds the plan's).
        $this->app->bindIf(ServiceOnboarding::class, SimpleServiceOnboarding::class);

        // The WordPress language, version and theme a new install takes from
        // the service's plan (the form's own in Community; the paid Admin Area
        // binds the plan's).
        $this->app->bindIf(WordPressInstallDefaults::class, FormWordPressInstallDefaults::class);

        // The plugins and themes the project's plan forbids (none in
        // Community; the paid Admin Area binds the plan's blacklists).
        $this->app->bindIf(WordPressBlacklist::class, NoWordPressBlacklist::class);

        // The project template the simple and quick onboarding installs from
        // (none in Community; the paid Admin Area binds the plan's).
        $this->app->bindIf(OnboardingTemplate::class, NoOnboardingTemplate::class);

        // A service's DNS and e-mail servers: the hosting pages' flags and the
        // service's privilege list (none in Community; the paid Admin
        // Area binds the service's servers and plan).
        $this->app->bindIf(ServiceDnsEmail::class, NoServiceDnsEmail::class);

        // A new domain whose zone the service's DNS server already has for
        // someone else (none in Community; the paid Admin Area asks the server).
        $this->app->bindIf(ExistingDnsZones::class, NoExistingDnsZones::class);

        // The e-mail accounts and storage in a project's usage (none in
        // Community; the paid Admin Area reads the service's e-mail server).
        $this->app->bindIf(ServiceEmailUsage::class, NoServiceEmailUsage::class);

        // A project's featured plugins and themes (none in Community;
        // the paid Admin Area binds its packages').
        $this->app->bindIf(ProjectFeaturedItems::class, NoProjectFeaturedItems::class);

        // The limits a client may set on a project and their ceilings (no
        // ceiling in Community; the paid edition binds the plan's values).
        $this->app->bindIf(ProjectLimits::class, EngineProjectLimits::class);

        // Whether the panel still has an uncompleted migration, for the Client
        // Area's `/home` badge (always none in Community; the paid Admin Area
        // binds its `imports` table).
        $this->app->bindIf(UncompletedImports::class, NoUncompletedImports::class);

        // Whether Google Analytics is set up, for the Client Area's `/home`
        // Advanced menu entry (never in Community; the paid Admin Area binds
        // its default enabled integration).
        $this->app->bindIf(GoogleAnalyticsStatus::class, NoGoogleAnalyticsStatus::class);

        // The single-server licence's project limit: none in Community; the
        // paid Admin Area binds the injected licensing client's answer.
        $this->app->bindIf(LicenceProjectLimit::class, NoLicenceProjectLimit::class);

        // Whether a project in diagnostic mode refuses actions (never in Community;
        // the paid Admin Area binds its `diagnostic_statuses` rows).
        $this->app->bindIf(DiagnosticMode::class, NoDiagnosticMode::class);

        // The state of the panel's SSL order per domain (none in Community; the
        // paid Admin Area binds its `ssl_orders`).
        $this->app->bindIf(SslOrderStatuses::class, NoSslOrderStatuses::class);

        // A project's visitors from a report provider other than the Engine's
        // AWStats (none in Community; the paid Admin Area binds its default
        // report provider's).
        $this->app->bindIf(VisitorStatistics::class, NoVisitorStatistics::class);

        // Social-login credentials kept by the panel (none in Community: the host
        // reads config/services.php; the paid Admin Area binds its enabled
        // auth integrations).
        $this->app->bindIf(SocialLoginCredentials::class, NoSocialLoginCredentials::class);

        // Where a project's backups go (the first Engine container in Community;
        // the paid Admin Area binds its backup container rules).
        $this->app->bindIf(BackupDestination::class, FirstEngineBackupContainer::class);
        // One Engine: a backup is restored on the server that keeps it.
        $this->app->bindIf(CrossServerBackups::class, NoCrossServerBackups::class);
        // Every server its own Engine; a panel with several servers binds how it tells them apart.
        $this->app->bindIf(EngineAliases::class, NoEngineAliases::class);
        // No plan, no backup limits; the paid Admin Area binds the container's or plan's.
        $this->app->bindIf(BackupLimits::class, NoBackupLimits::class);

        // The project's opt-out of the report provider's tag (none in
        // Community; the paid Admin Area binds the project's setting).
        $this->app->bindIf(ReportProviderTag::class, NoReportProviderTag::class);

        // The type of a project's server: an Engine (Multi binds the
        // control-panel types).
        $this->app->bindIf(ServerTypes::class, EngineServerTypes::class);
        // Whether that server makes its own backups (Multi binds WP Cloud's).
        $this->app->bindIf(ServerBackupSystems::class, EngineBackupSystems::class);
        // How a server's own failure text reads in the Client Area: an Engine's as
        // it is (Multi binds the control panels' wording).
        $this->app->bindIf(ServerTextForClients::class, VerbatimServerText::class);

        // The schedule a project without one starts from (none in the controller:
        // the Community edition binds the Settings defaults of its own projects).
        $this->app->bindIf(DefaultBackupSchedule::class, NoDefaultBackupSchedule::class);

        // Editable notification templates (none in Community: the notifications
        // keep their own texts; the paid Admin Area binds its template store).
        $this->app->bindIf(NotificationTemplates::class, NoNotificationTemplates::class);

        // The collaboration link's Atarim settings: the host binds
        // them from its settings table; without a host binding the integration
        // is off, so the route answers its "Integration is disabled" 422 instead
        // of failing to resolve.
        $this->app->bindIf(AtarimSettings::class, static fn (): AtarimSettings => new AtarimSettings(enabled: false, referralLink: ''));

        // The staging retry deletes and re-creates the failed staging.
        $this->app->bindIf(StagingRetrier::class, DeleteAndRecreateStagingRetrier::class);

        $this->app->bindIf(PrimaryDomainSwitcher::class, EnginePrimaryDomainSwitch::class);

        // The sync resolves every scope tagged under MirrorDeletionScope,
        // including the controller's `replacing_at` scope.
        $this->app->singleton(ReplacingMarkerDeletionScope::class);
        $this->app->tag([ReplacingMarkerDeletionScope::class], MirrorDeletionScope::TAG);
        $this->app->when(ApplicationSynchronizer::class)
            ->needs('$deletionScopes')
            ->give(fn () => $this->app->tagged(MirrorDeletionScope::TAG));

        // The Client Area notification delivery; the listener is registered in boot().
        $this->app->singleton(ApplicationNotifier::class);
        $this->app->singleton(SendApplicationNotification::class);

        // The WordPress URL rewrite after a domain rename; the listener is
        // registered in boot().
        $this->app->singleton(SearchReplaceOnDomainChange::class);

        // The onboarding form's wordpress.org catalog
        // (`routes/onboarding_catalog.php`).
        $this->app->singleton(WordPressOrg::class);

        // `<panel>/mcp`'s own tools: the Client Area's, and the ones a
        // package adds from its `boot()`.
        $this->app->singleton(McpToolCatalogue::class);

        // The panel-side domain reachability probe; certificates are the
        // Engine's `ssl-check`.
        $this->app->singleton(DomainProbe::class);
        $this->app->singleton(PinnedProbe::class, SslProbe::class);

        // Outbound requests to user-controlled hosts are guarded/probed by
        // injected services so tests can fake them.
        $this->app->bind(HostResolver::class, DnsHostResolver::class);
        $this->app->bind(HostGuard::class, DnsHostGuard::class);

        // The panel's `git_operations` log and the auto-deploy hooks with the
        // provider webhook are the defaults.
        $this->app->bindIf(GitOperationRecorder::class, GitOperationLog::class);
        $this->app->bindIf(GitAutoDeployHooks::class, GitAutoDeployService::class);

        // The classic-onboarding attacher is the default; it delegates to the
        // plain `POST source` `EngineGitSourceAttacher`.
        $this->app->bindIf(GitSourceAttacher::class, ClassicOnboardingGitAttacher::class);
        $this->app->bindIf(PreCreatedSites::class, NoPreCreatedSites::class);

        // OAuth for `/mcp` (Laravel Passport): its `/oauth/*` routes get the
        // Secure session cookie the host's `api` group sets, and its keys are
        // made on first use.
        /** @var list<string> $passportMiddleware */
        $passportMiddleware = (array) config('passport.middleware', []);
        config(['passport.middleware' => array_values(array_unique([SecureSessionCookie::class, ...$passportMiddleware]))]);
        $this->app->beforeResolving(AuthorizationServer::class, static fn () => PassportKeys::ensure());
        $this->app->beforeResolving(ResourceServer::class, static fn () => PassportKeys::ensure());
    }

    public function boot(Router $router): void
    {
        // Named limiter for every route that makes the Engine/panel fetch a
        // user-controlled host, its own bucket per user.
        RateLimiter::for('outbound', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));

        RateLimiter::for('ssl-check', fn (Request $request) => Limit::perMinute(120)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));

        // Reading a masked secret is a rare action; the bucket is per user, so
        // one account cannot lock another out. Laravel sorts the throttle ahead
        // of the route's `log-secret-reveal` and it throws before that
        // middleware sees an answer, so the refused request is recorded here
        // with the same answer the exception would have produced.
        // A wrong password or code is not guessed faster here than at the
        // sign-in; a reveal is one value at a time, so a page of them fits.
        RateLimiter::for('env-file-confirm', fn (Request $request) => Limit::perMinute(5)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('env-file-reveal', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('secrets-reveal', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip())
            ->response(static function (Request $request, array $headers): Response {
                app(LogSecretReveal::class)->refused($request, 429);

                throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
            }));

        // Passport's own tables (it publishes them instead of loading them), then the package's.
        $this->loadMigrationsFrom([
            dirname((string) (new \ReflectionClass(Passport::class))->getFileName(), 2).'/database/migrations',
            __DIR__.'/../database/migrations',
        ]);

        // The package translations (`general`, and the CA notification texts
        // `notifications`).
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'client-area');

        $this->publishes([
            __DIR__.'/../config/client-area.php' => config_path('client-area.php'),
        ], 'client-area-config');

        $router->aliasMiddleware('privilege', EnsureApplicationPrivilege::class);
        $router->aliasMiddleware('privilege-user', EnsureUserPrivilege::class);
        // A user who must change their password or set up the forced 2FA
        // (old `enforce_user_action`).
        $router->aliasMiddleware('user-action', RefusePendingUserAction::class);
        // Who reads the API access answer: the Community owner, or whom `/home` lets choose a Connect AI token's commands.
        $router->aliasMiddleware('connect-ai.commands', ConnectAiCommandChoice::class);
        // The activity log is a Client Area feature: the alias
        // is the recording middleware itself.
        $router->aliasMiddleware('activity', LogActivity::class);
        // Every secret reveal is recorded, granted or refused; unlike `activity`
        // it also records the failed attempts the route's own guards answer.
        $router->aliasMiddleware('log-secret-reveal', LogSecretReveal::class);
        $router->aliasMiddleware(EnsureEnvFileConfirmed::ALIAS, EnsureEnvFileConfirmed::class);
        // What a demo panel refuses up front (a one-click login, a new project,
        // a write to an outside system): before the route's own checks.
        $router->aliasMiddleware(RefuseInDemo::ALIAS, RefuseInDemo::class);

        // Jobs and services request a notification through
        // `ClientAreaNotificationRequested`, and the controller delivers it.
        Event::listen(ClientAreaNotificationRequested::class, SendApplicationNotification::class);
        Event::listen(ClientAreaNotificationRequested::class, QueueProjectScreenshot::class);
        // PanelAlpha Hub monitoring events (hub-connect-contract.md §6a): app
        // down/up and removal after each sync, install and backup outcomes,
        // recorded while the product's `HubMonitoring` says so.
        Event::listen(EngineProjectsSynced::class, RecordHubAppChanges::class);
        Event::listen(ClientAreaNotificationRequested::class, RecordHubAppNotifications::class);

        // Connect AI scopes follow the users' projects: a real sync,
        // a new mirror row and removed rows queue the scope sync of the token
        // owners. The listener only queues; the job calls the Engine.
        // Before the scope sync below queues its job: the deleted projects leave the keys' limits first.
        Event::listen(ProjectsUnmirrored::class, PruneDeletedProjectScopes::class);
        Event::listen([EngineProjectsSynced::class, ProjectMirrored::class, ProjectsUnmirrored::class], SyncMcpScopes::class);

        Event::listen(EngineProjectsSynced::class, QueueMissingWordPressDetails::class);
        Event::listen(EngineProjectsSynced::class, QueueMissingSourceDetails::class);

        // After a committed domain rename the controller runs the WordPress
        // search-replace. No tunnel cleanup is needed: the Engine's rename deletes the
        // old main domain row and its tunnels with it, and the panel keeps no
        // tunnel cache.
        Event::listen(ProjectDomainChanged::class, SearchReplaceOnDomainChange::class);
        Event::listen([ProjectDomainCreated::class, ProjectDomainDeleted::class, ProjectDomainChanged::class], ForgetSslCheckOnDomainChange::class);

        // A demo panel sends no e-mail: a listener that answers false
        // cancels the message, whichever mailer, notification or job sends it
        // ({@see DemoMode}).
        Event::listen(MessageSending::class, static fn (): ?bool => DemoMode::on() ? false : null);
        // ... and runs no queued job that changes an Engine or another outside
        // system, from the queue or at once.
        $this->callAfterResolving(BusDispatcher::class, static function (BusDispatcher $bus): void {
            $bus->pipeThrough([DemoMode::skipJobs(...)]);
        });

        // The Engine client's exceptions carry facts only; the Client Area's
        // answers to them (statuses, the old-style 422s, the redaction of
        // Engine internals) are registered here.
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                EngineErrors::register($handler);
            }
        });

        // {application} is always resolved for the current user, so a project
        // the user cannot see is a 404 on every route that uses it.
        Route::bind('application', function (string $value) {
            $user = request()->user();
            abort_if($user === null, 401);
            abort_unless(ctype_digit($value), 404);

            return $this->app->make(ApplicationRepository::class)->findForUser($user, (int) $value);
        });

        $this->registerRoutes();

        // Each package prunes only its own models (the API activity log is
        // panelalpha/api-logs').
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('model:prune', ['--model' => [ActivityLog::class, GitOperation::class]])
                ->daily()
                ->name('prune-client-area-tables');

            // Follow the Engine's hook deploys of projects with
            // auto-deploy on (notifications, `webhook_pull`, last commit).
            // The schedule name keeps the overlap mutex stable.
            $schedule->job(new FollowGitHookDeploysJob)->everyFiveMinutes()->name('follow-git-hook-deploys')->withoutOverlapping();

            // The Engine runs the backup schedules; their ends reach the
            // users (old `CreateAutomaticBackup` notifications) within a
            // minute.
            $schedule->job(new NotifyAutomaticBackupsJob)->everyMinute()->name('notify-automatic-backups')->withoutOverlapping();

            // Projects over their plan's disk limit: warned, suspended after the
            // grace period, brought back once under it, in every edition. The
            // Engine measures every 15 minutes; a demo panel changes no Engine.
            $schedule->call(static fn (): array => app(DiskLimitEnforcer::class)->run())
                ->everyFifteenMinutes()
                ->name('disk-limits')
                ->withoutOverlapping()
                ->skip(static fn (): bool => DemoMode::on());

            $schedule->call(static fn () => app(McpOAuthTokens::class)->prune())->daily()->name('mcp-oauth-prune')->withoutOverlapping();
            // A panel moved before its certificate could be issued asks again,
            // then lets the name it kept answering on go.
            $schedule->call(static fn () => app(PanelAddressMove::class)->finishPending())
                ->everyFifteenMinutes()
                ->name('panel-address-certificate')
                ->withoutOverlapping()
                ->skip(static fn (): bool => DemoMode::on() || app(PanelSettings::class)->get(PanelAddressMove::PENDING) === null);
            // The records of the backups Engines kept for deleted projects follow
            // the Engines' retention.
            $schedule->call(static fn () => app(KeptBackups::class)->syncAll())->daily()->name('kept-backups-sync')->withoutOverlapping();
            // Every user API call is the panel's own: the backing Engine tokens go.
            // A demo panel deletes no Engine token ({@see DemoMode}).
            $schedule->call(static fn () => app(BackingTokens::class)->retire())->hourly()->name('user-api-retire-backing-tokens')->withoutOverlapping()
                ->skip(static fn (): bool => DemoMode::on());
            $schedule->command('passport:purge')->daily()->name('passport-purge')->withoutOverlapping();
            // The Engines hold the panel's backup key: one added, updated,
            // reinstalled or that lost its keys is given them again. A demo
            // panel changes no Engine ({@see DemoMode}).
            $schedule->command(SyncBackupKeyCommand::NAME)->everyFiveMinutes()->name('backup-key-sync')->withoutOverlapping()
                ->skip(static fn (): bool => DemoMode::on());
            // The loading-speed scores of projects a deploy has not measured
            // (older, mirrored or imported projects, failed measurements): a
            // few each day, queued and quiet.
            $schedule->command(CachePageSpeedCommand::NAME, ['--missing-only', '--limit='.PerformanceScoreBackfill::DAILY_LIMIT])
                ->daily()
                ->name('cache-missing-pagespeed')
                ->withoutOverlapping();
            // The thumbnail of projects that still have none: two at a time
            // at most, each tried less often after every failure
            // ({@see ThumbnailRetry}). A Lighthouse report only reads the
            // Engine, so a demo panel runs it too.
            $schedule->call(static fn (): array => app(ThumbnailRetry::class)->queue())
                ->everyFiveMinutes()
                ->name(ThumbnailRetry::SCHEDULE_NAME)
                ->withoutOverlapping();
        });

        // Single-user mode is all or nothing: every provider has
        // registered by now, so an edition that replaced only some of the four
        // contracts fails the boot here and never serves.
        SingleUserMode::active($this->app);

        // The operator's adoption of Engine MCP tokens minted before the panel recorded their owner.
        if ($this->app->runningInConsole()) {
            $this->commands([McpAdoptTokenCommand::class, CachePageSpeedCommand::class, SyncBackupKeyCommand::class, OpenApiExportCommand::class]);
        }

        // Connect AI is registered in every edition:
        // each token is minted per user, scoped to that user's projects, and
        // `/mcp` forwards only tokens the panel minted.
        $this->registerMcp();
        $this->registerMcpOAuth();
    }

    /**
     * The Client Area's `/api` routes.
     */
    private function registerRoutes(): void
    {
        // Every Client Area route file is mounted through the same helper, so
        // the prefix and middleware stack are the same for each.
        ClientAreaRoutes::group(function (): void {
            require __DIR__.'/../routes/api.php';
            require __DIR__.'/../routes/hosting.php';
            require __DIR__.'/../routes/git.php';
            require __DIR__.'/../routes/logs.php';
            require __DIR__.'/../routes/reporting.php';
            require __DIR__.'/../routes/app_users.php';
            require __DIR__.'/../routes/domain_change.php';
            require __DIR__.'/../routes/site_protection.php';
            require __DIR__.'/../routes/cloudflare_tunnel.php';
            require __DIR__.'/../routes/wordpress.php';
            // The per-project labels (`activity`, `privilege:`).
            require __DIR__.'/../routes/labels.php';
            // The activity history (`privilege:general.view_logs`).
            require __DIR__.'/../routes/activity.php';
            // The preview tunnels (`privilege:hosting.phpmyadmin_sso`).
            require __DIR__.'/../routes/preview.php';
            // The deploy history (`privilege:general.view_logs`), read from
            // the Engine.
            require __DIR__.'/../routes/deploy_history.php';
            // The onboarding catalog (no privilege, no throttle).
            require __DIR__.'/../routes/onboarding_catalog.php';
            // The probe and certificate routes (`throttle:outbound`).
            require __DIR__.'/../routes/probes.php';
            // The git operation log (no privilege).
            require __DIR__.'/../routes/git_history.php';
            // The auto-deploy toggle (`privilege:general.manage_git`).
            require __DIR__.'/../routes/git_auto_deploy.php';
        });

        // The project tools that run no Client Area route of their own get
        // one, so the Vue app, a REST key and MCP share them; mounted once
        // every package has added its tools to the catalogue.
        $this->app->booted(function (): void {
            ClientAreaRoutes::group(fn () => ProjectToolRoutes::register($this->app->make(McpToolCatalogue::class)->classes()));
        });

        // The user's labels (`/labels`): under `/api` with `api` + `auth` and
        // without the Client Area's `activity` middleware, so not through
        // `ClientAreaRoutes::group()`.
        Route::prefix('api')->middleware(['api', 'auth', 'user-action'])->group(function (): void {
            require __DIR__.'/../routes/user_labels.php';
        });

        // The Atarim collaboration link: under `/api` with `api` + `auth` and
        // without the Client Area's `activity` middleware
        // (`privilege:general.collaboration`). It reads the `AtarimSettings`
        // the host binds from its `settings` table.
        Route::prefix('api')->middleware(['api', 'auth', 'user-action'])->group(function (): void {
            require __DIR__.'/../routes/collaboration.php';
        });

        // The Tasks list and the API access answer of Connect AI's command
        // choice on a panel with several users; the Community package serves
        // both addresses itself, with the owner's Engine list and switches.
        if (! BootedEdition::boots(EditionMode::COMMUNITY)) {
            RateLimiter::for('client-area.tasks', function (Request $request): Limit {
                /** @var int|string|null $id */
                $id = $request->user()?->getAuthIdentifier();

                return Limit::perMinute(120)->by($id !== null ? (string) $id : (string) $request->ip());
            });
            RateLimiter::for('client-area.api-access', function (Request $request): Limit {
                /** @var int|string|null $id */
                $id = $request->user()?->getAuthIdentifier();

                return Limit::perMinute(30)->by($id !== null ? (string) $id : (string) $request->ip());
            });

            Route::prefix('api/community')->middleware(['api', 'auth', 'user-action'])->group(function (): void {
                Route::get('/tasks', [TasksController::class, 'index'])
                    ->middleware('throttle:client-area.tasks')
                    ->name('client-area.tasks.index');
                // The Tasks page's open row reads this address on every edition (the Community
                // package's `community.tasks.logs`); the paid images have no Community package.
                Route::get('/tasks/{task}/logs', [TasksController::class, 'logs'])
                    ->where('task', '[0-9]+(?::[0-9]+)?')
                    ->middleware('throttle:client-area.tasks')
                    ->name('client-area.tasks.logs');
            });
            // The token dialog's read has its own address here: `/api/community/*`
            // is the Community panel's, and answers 404 on a paid edition.
            Route::prefix('api/connect-ai')->middleware(['api', 'auth', 'user-action'])->group(function (): void {
                Route::get('/api-access', [ApiAccessController::class, 'show'])
                    ->middleware(['connect-ai.commands', 'throttle:client-area.api-access'])
                    ->name(self::API_ACCESS_ROUTE);
            });
            // The answer is the browser's, as the Community owner's is: no key reads it.
            $this->app->make(McpToolCatalogue::class)->exclude([self::API_ACCESS_ROUTE => McpToolCatalogue::OWN_KEYS]);
            // A task's log is the project tool `task_log_list`; this read is the Tasks page's open row.
            $this->app->make(McpToolCatalogue::class)->exclude([
                'client-area.tasks.logs' => 'The Tasks page\'s open row; a task\'s log is the task_log_list tool of its project.',
            ]);
        }
    }

    /**
     * The Connect AI MCP surface: the token routes, the
     * activity log and the `/mcp` gatekeeper, with the `mcp` limiter.
     */
    private function registerMcp(): void
    {
        // `throttle:mcp` (60/min) on the token **and** the real client IP, so
        // rotating a bearer does not reset the bucket. Token buckets key on an
        // id and a digest of the bearer, never the raw bearer. `$request->ip()`
        // is the real client because the container nginx is a trusted proxy.
        RateLimiter::for('mcp', function (Request $request): array {
            $answer = fn (Request $request, array $headers): JsonResponse => $this->mcpRateLimited($request, $headers);
            $limits = [Limit::perMinute(60)->by('mcp-ip:'.($request->ip() ?? 'unknown'))->response($answer)];

            // An OAuth connection's key, which its Passport token stands for.
            $oauth = McpRouter::oauthToken($request);
            $token = $oauth !== null
                ? 'user-api-token:'.$oauth->id
                : McpGate::limiterKey($request->bearerToken()) ?? UserApiTokens::limiterKey($request->bearerToken());
            if ($token !== null) {
                $limits[] = Limit::perMinute(60)->by($token)->response($answer);
            }

            return $limits;
        });

        $this->loadRoutesFrom(__DIR__.'/../routes/mcp.php');
    }

    /**
     * `throttle:mcp`'s answer. A call with a user MCP key is logged for the
     * key's owner, as the REST gate logs its rate limit.
     *
     * @param  array<string, mixed>  $headers
     */
    private function mcpRateLimited(Request $request, array $headers): JsonResponse
    {
        $response = McpTurnedOff::tooManyRequests($request, $headers);
        $key = McpRouter::keyOfCall($request);
        if ($key !== null) {
            $error = Payload::object(Payload::object($response->getData(true))['error'] ?? null);
            $this->app->make(UserApiActivity::class)->recordMcpRefusal($request, $key, Payload::string($error['message'] ?? null));
        }

        return $response;
    }

    /**
     * OAuth for `/mcp` in every edition, the way laravel/mcp documents it:
     * Passport is the authorization server (authorization code with PKCE,
     * rotating refresh tokens) and `Mcp::oauthRoutes()` adds discovery and
     * dynamic client registration. The panel adds the consent page's API, the
     * bearer swap in front of `/mcp` (`McpOAuthBearer`) and CORS. The Engine
     * token behind an approval reaches only that user's projects, and the
     * edition's `UserApiPolicy` decides whether the user may use MCP at all.
     */
    private function registerMcpOAuth(): void
    {
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));
        // A client that asks for no scope gets the one `/mcp` checks for.
        Passport::defaultScopes([Registrar::OAUTH_SCOPE]);

        // Passport's consent screen is the Client Area's page: the request
        // stays in the session, the page reads it from the API below.
        Passport::authorizationView(static fn (): RedirectResponse => redirect()->to(OAuthGuestToSignIn::CONSENT_PATH));

        // A PKCE method other than the advertised `S256` is refused first, for a
        // guest too; then a guest on `/oauth/authorize` signs in on the Client Area first
        // (Passport registers the route in its own boot).
        $this->app->booted(static function (): void {
            Route::getRoutes()->getByName('passport.authorizations.authorize')?->middleware([OAuthPkceS256Only::class, OAuthGuestToSignIn::class]);
            // Approve only what the user chose on the consent page, and only while MCP is on.
            Route::getRoutes()->getByName('passport.authorizations.approve')?->middleware(OAuthApproveNeedsChoice::class);
            Route::getRoutes()->getByName('passport.authorizations.deny')?->middleware(OAuthDenyForgetsChoice::class);
        });

        // Native clients' private-use redirect schemes (RFC 8252 §7.1); which
        // http(s) redirects are allowed is `McpOAuthRedirectPolicy`'s rule.
        $schemes = Payload::strings(config('mcp.custom_schemes', []));
        config(['mcp.custom_schemes' => array_values(array_unique([...$schemes, 'cursor', 'vscode', 'vscode-insiders', 'windsurf', 'claude']))]);

        // Dynamic client registration is anonymous: per IP and rare.
        RateLimiter::for('mcp-oauth-register', fn (Request $request): array => [
            Limit::perMinute(10)->by('mcp-oauth-register:'.(string) $request->ip()),
            Limit::perDay(100)->by('mcp-oauth-register-day:'.(string) $request->ip()),
        ]);
        RateLimiter::for('mcp-oauth-consent', function (Request $request): Limit {
            /** @var int|string|null $id */
            $id = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(30)->by($id !== null ? (string) $id : (string) $request->ip());
        });

        Route::group([], static function (): void {
            Mcp::oauthRoutes();
        });
        // laravel/mcp names its routes after adding them, so the name lookup
        // knows them only once refreshed; without it the lookup is null and
        // the register route would silently go without its middleware.
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->getByName('mcp.oauth.register')?->middleware(['throttle:mcp-oauth-register', McpOAuthRedirectPolicy::class, McpOAuthClientNamePolicy::class]);

        // `user-action`: a held user approves no AI client until they did what they must.
        // `activity`: the approval replaces the client's key, so it is in the user's log like any key made by hand.
        Route::prefix('api/community/mcp-oauth')->middleware(['api', 'auth', 'user-action', 'throttle:mcp-oauth-consent', 'activity'])->group(function (): void {
            require __DIR__.'/../routes/mcp-oauth-consent.php';
        });

        // Global, not on the route: it must swap the bearer before the
        // Client Area route's `throttle:mcp` and gatekeeper read it.
        $kernel = $this->app->make(HttpKernel::class);
        if ($kernel instanceof FoundationHttpKernel) {
            $kernel->pushMiddleware(McpOAuthBearer::class);
        }

        /** @var list<string> $paths */
        $paths = (array) config('cors.paths', []);
        config(['cors.paths' => array_values(array_unique([...$paths, 'oauth/*', '.well-known/oauth-*']))]);
    }
}
