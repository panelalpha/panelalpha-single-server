<?php

namespace PanelAlpha\ClientArea\Http\Presenters;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use PanelAlpha\ClientArea\Access\EditionMode;
use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\DiskLimits\DiskLimitEnforcer;
use PanelAlpha\ClientArea\DiskLimits\DiskUse;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\DiagnosticMode;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Contracts\SslOrderStatuses;
use PanelAlpha\ClientArea\Events\ProjectListPresented;
use PanelAlpha\ClientArea\Events\ProjectListPresenting;
use PanelAlpha\ClientArea\Hosting\DetectedCertificates;
use PanelAlpha\ClientArea\Hosting\PreviewTunnelService;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\ImportDetailsPresenter;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\ApplicationLabel;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Projects\AppCredentials;
use PanelAlpha\ClientArea\Projects\DeployState;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PanelAlpha\ClientArea\Projects\RunState;
use PanelAlpha\ClientArea\Projects\StackDetector;
use PanelAlpha\ClientArea\Projects\StagingService;
use PanelAlpha\ClientArea\Projects\VisibleStagings;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\MeasuredBandwidth;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Contracts\ServerIpv4Addresses;
use PanelAlpha\ClientArea\Contracts\ServerBackupSystems;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceDnsEmail;
use PanelAlpha\ClientArea\Contracts\VisitorStatistics;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Contracts\ProjectLimits;
use PanelAlpha\ClientArea\Contracts\ProjectSharing;
use PanelAlpha\ClientArea\Contracts\ReportProviderTag;
use PanelAlpha\EngineClient\EngineHealth;

/**
 * Builds the project item the Client Area expects (the old panel's
 * InstanceResource shape) from a local Application row and the last Engine payload.
 *
 * Values come from the mirror's `engine_payload` (details, config, domain_names)
 * – never a live Engine call – so lists stay one query.
 *
 * `id` and `server_account_id` are both the local Application id: in
 * single-server the CA's "server account" is the same Engine project.
 */
final class ProjectPresenter
{
    public function __construct(
        private readonly AccessResolver $access,
        private readonly DeployState $deploys,
        private readonly ServiceDirectory $services,
        private readonly DiagnosticMode $diagnosticMode,
        private readonly ImportDetailsPresenter $imports,
        private readonly ProjectSharing $sharing,
        private readonly ServiceDnsEmail $dnsEmail,
        private readonly Dispatcher $events,
        private readonly ServiceOnboarding $onboarding,
        private readonly ProjectLimits $limits,
        private readonly ReportProviderTag $reportProviderTag,
        private readonly ServerIpv4Addresses $serverIps,
        private readonly VisitorStatistics $statistics,
        private readonly PanelEdition $edition,
        private readonly EngineHealth $health,
        private readonly ServerTypes $serverTypes,
        private readonly ServerBackupSystems $backupSystems,
        private readonly VisibleStagings $visibleStagings,
    ) {}

    /** The edition's answer while a list is presented (read once, not per row). */
    private ?bool $listCopies = null;

    /**
     * The list's projects whose access details popup the user dismissed, read
     * once while a list is presented; null outside a list.
     *
     * @var array<int, true>|null
     */
    private ?array $listDismissed = null;

    /**
     * Whether each Engine answers, read once per Engine while a list is
     * presented; null outside a list.
     *
     * @var array<int, bool>|null
     */
    private ?array $listAnswering = null;

    private function engineAnswering(?int $engineId): bool
    {
        // A project with no Engine (a deleted staging row in a notification) has nothing to ask.
        if ($engineId === null) {
            return true;
        }
        if ($this->listAnswering === null) {
            return $this->health->isAnswering($engineId);
        }

        return $this->listAnswering[$engineId] ??= $this->health->isAnswering($engineId);
    }

    /**
     * Whether the edition copies projects at all: every edition but Community.
     */
    private function editionCopies(): bool
    {
        return $this->listCopies ?? ! EditionMode::isCommunity($this->edition->edition());
    }

    /**
     * @param  EloquentCollection<int, Application>  $applications
     * @return list<array<string, mixed>>
     */
    public function presentList(EloquentCollection $applications, Authenticatable $user): array
    {
        // Labels are read directly: one label query for the whole list.
        $applications->loadMissing(['applicationLabels', 'wordpressAsyncStatuses', 'wordpressInstall', 'wordpressImport', 'stagingOf.wordpressInstall']);
        $stagingsByParent = $applications->filter->isStaging()->groupBy('staging_of_id');

        // The edition's per-project lookups (service, owner, shares, servers)
        // are batched for the whole list.
        $this->events->dispatch(new ProjectListPresenting($applications, $user));
        $this->listCopies = $this->editionCopies();
        $this->listAnswering = [];
        try {
            $ids = [];
            foreach ($applications as $application) {
                $ids[] = $application->id;
            }
            $this->listDismissed = AppCredentials::dismissedAmong($ids, $user);

            /** @var list<array<string, mixed>> $items */
            $items = $applications
                ->reject->isStaging()
                ->map(fn (Application $app) => $this->present($app, $user, $stagingsByParent->get($app->id, collect())))
                ->values()
                ->all();
        } finally {
            $this->listCopies = null;
            $this->listDismissed = null;
            $this->listAnswering = null;
            $this->events->dispatch(new ProjectListPresented);
        }

        return $items;
    }

    /**
     * The project right after the panel started its install deploy (retry-install):
     * the Engine may not have started the deploy yet, so its newest deploy is
     * still the failed one, while the CA must follow the new one
     * (`OnboardingModalWrapper.vue:1654-1656` replaces the item with this
     * answer) – the installation is `in_progress` by definition.
     *
     * @return array<string, mixed>
     */
    public function presentInstalling(Application $app, Authenticatable $user): array
    {
        $item = $this->present($app, $user);
        $async = Payload::object($item['async_status'] ?? null);
        $async['installation'] = DeployState::INSTALL_IN_PROGRESS;
        $item['async_status'] = $async;

        return $item;
    }

    /**
     * @param  Collection<int, Application>|null  $stagings  null = the ones the user sees
     * @return array<string, mixed>
     */
    public function present(Application $app, Authenticatable $user, ?Collection $stagings = null, int $depth = 0): array
    {
        $payload = $app->engine_payload ?? [];
        $details = $this->clientDetails($app, $payload);
        $config = Payload::object($payload['config'] ?? null);
        $service = $this->services->ofApplication($app);
        // The service's DNS and e-mail servers and the project's zone (none
        // in Community).
        $servers = $this->dnsEmail->projectFields($app, $service);
        $stagings = $this->presentedStagings($app, $user, $stagings);
        $this->loadPresentedRelations($app);

        $createdAt = $app->engine_created_at?->toJSON() ?? Payload::nullableString($payload['created_at'] ?? null);
        $ipv4 = $this->ipv4($config);
        $git = $this->gitRepository($app, $details);
        // Raw Engine details (before the sanitised `error` / dns flag) feed the
        // shared homedir / mysql prefix / ip derivation.
        $accountDerived = $this->accountDerived($app, $config, Payload::object($payload['details'] ?? null), $ipv4);
        $appType = $app->presentedType();
        $credentials = AppCredentials::pointer($app);
        $sharing = $this->sharing->describe($app, $user);
        $privileges = $this->access->privileges($user, $app);
        $dnsSettings = $this->dnsSettings($service);

        return [
            ...$this->identityFields($app, $user, $appType, $details, $createdAt, $stagings, $depth),
            ...$this->ownershipFields($app, $sharing, $servers),
            ...$this->accountFields($app, $service, $privileges, $createdAt, array_merge($details, $accountDerived)),
            ...$this->usageFields($app, $payload, $details, $service),
            ...$this->stateFields($app, $details, $stagings, $servers),
            'server_settings' => $this->serverSettings($app),
            'plan_settings' => $this->planSettings($app, $service, $servers),
            ...$this->hostFields($service, $dnsSettings, $ipv4, Payload::strings($payload['domain_names'] ?? null), $servers),
            ...$this->appFields($app, $user, $payload, $appType, $git, $credentials, $sharing, $privileges),
        ];
    }

    /**
     * The Engine details as the Client Area may see them.
     *
     * The Engine's error text names home/system paths; the detail page must
     * not leak the raw `/home/…` text either, nor a control panel's own
     * words (its error ids, the server's login). The DNS badge's dismiss flag
     * is the panel's (old `details.dns_alerts_enabled`, default true;
     * `Instances.js:441`). The site password switch reads a bool, whatever
     * the Engine sent (Engine `UserResource.php:191`).
     *
     * @param  array<string, mixed>  $payload  the mirrored Engine project
     * @return array<string, mixed>
     */
    private function clientDetails(Application $app, array $payload): array
    {
        $details = Payload::object($payload['details'] ?? null);
        if (isset($details['error']) && is_string($details['error'])) {
            $details['error'] = EngineText::forClient(EngineText::sanitize($details['error']));
        }
        $details['dns_alerts_enabled'] = $app->dns_alerts_enabled !== false;
        $details['password_protection'] = ($details['password_protection'] ?? null) === true;

        return $details;
    }

    /**
     * The stagings to present inside the project, with what the presenter
     * reads loaded; the parent is handed down so a staging's push mapping
     * needs no query.
     *
     * @param  Collection<int, Application>|null  $stagings  null = the ones the user sees
     * @return Collection<int, Application>
     */
    private function presentedStagings(Application $app, Authenticatable $user, ?Collection $stagings): Collection
    {
        /** @var Collection<int, Application> $noStagings */
        $noStagings = new Collection;
        $stagings ??= $app->isStaging() ? $noStagings : $this->visibleStagings->of($app, $user);
        if ($stagings instanceof EloquentCollection) {
            $stagings->loadMissing(['applicationLabels', 'wordpressAsyncStatuses', 'wordpressInstall', 'wordpressImport']);
            if (! $app->isStaging()) {
                $stagings->each->setRelation('stagingOf', $app);
            }
        }

        return $stagings;
    }

    /**
     * A detail page must not query per app or staging: load everything the
     * presenter reads up front. The installation state is the Engine's and
     * queries nothing. A staging's push state is derived from its parent;
     * one query is fine on a detail page, and lists loaded the relation up
     * front.
     */
    private function loadPresentedRelations(Application $app): void
    {
        $app->loadMissing(['applicationLabels', 'wordpressAsyncStatuses', 'wordpressInstall', 'wordpressImport']);
        if ($app->isStaging()) {
            $app->loadMissing('stagingOf');
        }
    }

    /**
     * The records and the verification the domain dialogs show are the
     * service's (old `InstanceResource::getDnsVerificationSettings()`): the
     * plan's in the paid editions, the single server's A record here.
     *
     * @return array<string, mixed>
     */
    private function dnsSettings(HostingService $service): array
    {
        return Payload::object(Payload::object($this->onboarding->homeFields($service)['onboarding'] ?? null)['dns_settings'] ?? null);
    }

    /**
     * What the project is and where it stands: `id` to `version`.
     *
     * @param  array<string, mixed>  $details
     * @param  Collection<int, Application>  $stagings
     * @return array<string, mixed>
     */
    private function identityFields(Application $app, Authenticatable $user, string $appType, array $details, ?string $createdAt, Collection $stagings, int $depth): array
    {
        /** @var Collection<int, Application> $noStagings */
        $noStagings = new Collection;

        return [
            'id' => $app->id,
            'type' => $appType,
            'app_type' => $appType,
            'source' => $this->source($app),
            'name' => StagingService::displayName($app),
            // The old `www.`-less domain; `url` keeps the host the Engine serves
            // and the directory WordPress is in.
            'domain' => (string) ($app->presentedDomain() ?? ''),
            'url' => $app->siteUrl(),
            'status' => $app->status,
            // The label to show: `status`, or `running_with_errors` with the
            // Engine's warnings for an active project whose app did not come
            // up cleanly; a `failed` project lists why it failed. `status`
            // keeps its values for filters and sorts.
            'display_status' => RunState::displayStatus($app),
            'status_warnings' => RunState::warnings($app),
            'created_at' => $createdAt,
            'staging' => $app->staging_of_id,
            'staging_apps' => $stagings->map(fn (Application $staging) => $this->present($staging, $user, $noStagings, $depth + 1))->values()->all(),
            // A staging instance carries its parent, recursion-guarded (the
            // CA builds the staging top bar and modals from it).
            'parent_app' => $this->parentApp($app, $user, $depth),
            // The WordPress version the panel last read; the single project
            // answer queues a fresh read ({@see ProjectWordPressDetails}).
            'version' => $appType === Application::TYPE_WORDPRESS ? ProjectWordPressDetails::knownVersion($app) : null,
        ];
    }

    /**
     * Who owns the project, its labels and its main domain's SSL and zone:
     * `owned` to `dir`. Who owns it and who it is shared with is the
     * edition's answer; Community's is `true`, `null`, `[]`.
     *
     * @param  array{owned: bool, owner: array{name: string|null, email: string|null}|null, shared_access: list<array<string, mixed>>}  $sharing
     * @param  array<string, mixed>  $servers
     * @return array<string, mixed>
     */
    private function ownershipFields(Application $app, array $sharing, array $servers): array
    {
        $domain = (string) ($app->domain ?? '');

        return [
            'owned' => $sharing['owned'],
            'owner' => $sharing['owner'],
            'shared_access' => $sharing['shared_access'],
            'labels' => $this->labels($app),
            // The panel's automatic SSL order for the main domain, so a failing order shows on the client surface.
            'ssl_order_status' => $domain === '' ? 'none' : (app(SslOrderStatuses::class)->forDomains($app->id, [$domain])[$domain] ?? 'none'),
            'cdn_enabled' => false,
            'cdn_dns_records' => [],
            // Nothing checked yet: the CA probes the certificate the domain
            // serves only when this is an object, and a null left every
            // project's padlock red (CA: components/security/DnsSslIndicator.vue:402-420).
            // The certificate the panel last detected comes with its time, so a
            // fresh one is not asked for again on every list view.
            'domain_ssl_details' => [
                'installed_ssl_cert' => null,
                'installed_ssl_cert_checked_time' => null,
                ...DetectedCertificates::details($app, (string) ($app->presentedDomain() ?? '')),
            ],
            // The zone named after the project's domain on the service's DNS
            // server (old `Domain::findZone(true)`).
            'domain_zone' => $servers['domain_zone'],
            'domain_has_dns_zone' => $servers['domain_has_dns_zone'],
            // The document root is a **domain** detail on the Engine, not a
            // project one; no Engine key invents it here.
            'dir' => null,
        ];
    }

    /**
     * The user's privileges, the service and the server account: `privileges`
     * to `screenshot_time`.
     *
     * @param  list<string>  $privileges
     * @param  array<string, mixed>  $accountDetails
     * @return array<string, mixed>
     */
    private function accountFields(Application $app, HostingService $service, array $privileges, ?string $createdAt, array $accountDetails): array
    {
        return [
            'privileges' => Privileges::forProject($privileges, $app),
            'service_id' => $service->id,
            // A suspended or cancelled service names its own state: its projects are all `suspended` on the
            // Engine either way, and the Client Area words a cancelled service differently.
            'service_status' => in_array($service->status, ['suspended', 'cancelled'], true) ? $service->status : $app->status,
            'service_is_trial' => $service->isTrial,
            'service_trial_expiry_at' => $service->trialExpiresAt,
            'service_created_at' => $createdAt,
            'server_account_id' => $app->id,
            'server_account_status' => $app->status,
            'server_account_details' => $accountDetails,
            'plans.name' => $service->planName,
            'hosting_server_type' => $this->serverTypes->ofServer($app->engine_id),
            'screenshot_time' => $app->screenshotTime(),
        ];
    }

    /**
     * Usage, limits, scores and backups: `stats` to `automatic_backups_editable`.
     *
     * @param  array<string, mixed>  $payload  the mirrored Engine project
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function usageFields(Application $app, array $payload, array $details, HostingService $service): array
    {
        return [
            // Storage and bandwidth from the synced project's `disk` and
            // `bandwidth`, the visitors from a report provider.
            'stats' => $this->stats($app, $payload),
            // Usage, disk, the six limits and their ceilings (project-usage).
            'resources' => $this->resources($app),
            // The disk-limit warning: null unless the project is over its limit
            // or the panel suspended it for that ({@see DiskLimitEnforcer}).
            'disk_limit' => self::diskLimit($app),
            'details' => $details,
            'is_container' => $app->isContainer(),
            'theme_details' => null,
            // The loading-speed card's Lighthouse scores (0..1), stored with the
            // screenshot after a deploy (ScreenshotService::refresh()); null
            // until measured, which the CA shows as no data.
            'performance_score' => $app->performanceScore(),
            'backup_details' => [],
            'plugin_details' => [],
            // Unknown: the schedule is one Engine call per project and a list
            // must not make them. The project page asks for it and sets this
            // (CA: mixins/AutomaticBackupsSettingsFetchMixin.js:24).
            'has_automatic_backup' => null,
            'automatic_backup_count' => 0,
            'needs_recent_backup_warning' => false,
            'needs_backup_attention' => false,
            'automatic_backups_editable' => $service->automaticBackupsEditable,
        ];
    }

    /**
     * The service's DNS and e-mail, the install, import and diagnostic state,
     * whether the Engine answers and the async jobs: `service_has_dns` to
     * `async_status`.
     *
     * @param  array<string, mixed>  $details
     * @param  Collection<int, Application>  $stagings
     * @param  array<string, mixed>  $servers
     * @return array<string, mixed>
     */
    private function stateFields(Application $app, array $details, Collection $stagings, array $servers): array
    {
        return [
            'service_has_dns' => $servers['service_has_dns'],
            // The Cloudflare page's gate
            // (CA: components/AdvancedPagesSidebar.vue:36-41).
            'service_has_dns_cloudflare' => $servers['service_has_dns_cloudflare'],
            'service_has_email' => $servers['service_has_email'],
            // Panel-owned installation state from the deploy history;
            // the Engine's async_status has no `installation`.
            'install_details' => null,
            // A WordPress import's steps and progress;
            // null for every other project, which the CA reads as "not an
            // import" (`InstanceAvatar.vue:226-228`).
            'import_details' => $app->wordpressImport === null ? null : $this->imports->present($app->wordpressImport),
            // The panel's diagnostic mode (the paid edition's health checks,
            // `DiagnosticMode`; never in Community): the instance's own or its
            // hosting account's, as the old `InstanceResource`. The CA disables
            // its actions on it (views/instance/index.vue:289); the backend
            // does not refuse them.
            'diagnostic_mode' => $this->diagnosticMode->blockedEntity($app) !== null,
            // False while the project's Engine gives no answer: the rest of
            // this payload is the last synced copy, so the CA says the server
            // is not answering instead of showing it as up to date.
            'engine_answering' => $this->engineAnswering($app->engine_id),
            'async_status' => $this->asyncStatus($app, $details, $stagings),
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function serverSettings(Application $app): array
    {
        return [
            'domain_transfer_allowed' => false,
            // The panel runs the schedule itself (Engine `backup-schedule`)
            // unless the server makes its own backups: true hides the
            // Automatic Backups switch (CA: views/instance/Backups.vue:24).
            'uses_own_backup_system' => $this->backupSystems->usesOwnBackupSystem($app->engine_id),
            'is_staging_billable' => false,
            'force_separate_accounts' => false,
        ];
    }

    /**
     * The plan's project rules (old `InstanceResource` plan_settings): the
     * "Copy project" entries (CA: components/AdvancedPagesSidebar.vue:25,
     * components/instances/InstanceItemMenu.vue:64), the staging copy's
     * domain and name (components/modal/CreateStagingModal.vue:257-269) and
     * the "Set your domain" DNS check (components/modal/SetYourDomainModal.vue:684).
     * The project's own server decides whether its SFTP page offers SSH.
     * The Community panel refuses the copy
     * ({@see \PanelAlpha\ClientArea\Http\Controllers\Project\ProjectController::COPY_REFUSAL}),
     * so it never offers it.
     *
     * @param  array<string, mixed>  $servers
     * @return array<string, mixed>
     */
    private function planSettings(Application $app, HostingService $service, array $servers): array
    {
        return [
            'dns_management_enabled' => $servers['dns_management_enabled'],
            'copy_instance_allowed' => $service->copyAllowed && $this->editionCopies(),
            'domain_transfer_enabled' => false,
            'cdn' => ['provider_slug' => 'none'],
            'domain_for_staging' => ['type' => $service->stagingDomainType, 'fixed_domain' => $service->stagingFixedDomain],
            // The plan's site builder (Extendify, 10Web) takes the new
            // site over (CA: views/onboarding/super-quick.ts:162-165).
            'onboarding' => ['has_external_wordpress_builder' => $this->onboarding->hasExternalWordPressBuilder($service)],
            'eager_domain_dns_verification_enabled' => $service->eagerDomainDnsVerification,
            'convert_nested_subdomains_for_staging' => $servers['convert_nested_subdomains_for_staging'],
            // The plan's WordPress MCP switch: the Client Area offers the
            // WordPress MCP page only with it (AdvancedPagesSidebar.vue:101-103).
            'wordpress_mcp_enabled' => $service->wordpressMcpEnabled,
            ...$service->sshAccessSettings($this->serverTypes->changesSftpAccessType($app->engine_id)),
        ];
    }

    /**
     * The plan, the DNS records and the host's addresses and nameservers:
     * `plan_name` to `service_nameservers`. The Engine names the project's
     * host names `domain_names` and has no nameservers of its own: the
     * nameservers are the service's DNS server's (none in Community).
     *
     * @param  array<string, mixed>  $dnsSettings
     * @param  list<string>  $ipv4
     * @param  list<string>  $domainNames
     * @param  array<string, mixed>  $servers
     * @return array<string, mixed>
     */
    private function hostFields(HostingService $service, array $dnsSettings, array $ipv4, array $domainNames, array $servers): array
    {
        return [
            'plan_name' => $service->planName,
            // Old `InstanceResource:151` (CA: components/cards/details/SiteDetailsCard.vue:173).
            'plan_upgrade_link' => $service->upgradeLink,
            'dns_settings' => $dnsSettings,
            'onboarding_subdomain' => null,
            'host_ip_address' => $ipv4[0] ?? null,
            'host_ipv4_addresses' => $ipv4,
            'host_c_names' => $domainNames,
            'dns_nameservers' => $servers['dns_nameservers'],
            'service_nameservers' => $servers['service_nameservers'],
        ];
    }

    /**
     * Reporting, git, sign-in, previews and the app's generated login:
     * `health_checks` to `app_credentials`.
     *
     * @param  array<string, mixed>  $payload  the mirrored Engine project
     * @param  array<string, mixed>  $git
     * @param  array{available: bool, login_url: string|null, fields: list<array{kind: string}>}  $credentials
     * @param  array{owned: bool, owner: array{name: string|null, email: string|null}|null, shared_access: list<array<string, mixed>>}  $sharing
     * @param  list<string>  $privileges
     * @return array<string, mixed>
     */
    private function appFields(Application $app, Authenticatable $user, array $payload, string $appType, array $git, array $credentials, array $sharing, array $privileges): array
    {
        return [
            // CA: InstanceTopBarTabs.vue:208-213 reads `report_provider.status` on
            // every project with the Monitoring tab, so a null here throws and
            // drops the whole tab bar. The panel's reports come from the Engine,
            // with no tracking code to check: the old panel's answer for that case.
            'health_checks' => ['report_provider' => ['status' => 'not_applicable']],
            // The Advanced → Reporting page's switch (CA: packages/client-area/src/apis/Instances.js:192).
            'report_provider_tag_disabled' => $this->reportProviderTag->disabled($app),
            'can_auto_updates' => ['wordpress' => true],
            'git_repository' => $git,
            // WordPress signs in through the panel's own WordPress SSO. Any
            // other app does when its user script can log a user in: the
            // Engine's `app.admin_sso`, frozen at deploy from the `users:sso`
            // capability (Engine: core/app/Lib/Project/ProjectOverview.php:179-192;
            // old `Application::supportsAdminSso()`, the `users:sso` capability).
            'supports_admin_sso' => $appType === Application::TYPE_WORDPRESS
                || (Payload::object($payload['app'] ?? null)['admin_sso'] ?? null) === true,
            'temp_url' => null,
            'preview_site' => PreviewTunnelService::remembered($app),
            'app_credentials' => $this->appCredentials($app, $user, $credentials, $sharing, $privileges),
        ];
    }

    /**
     * The login the app's recipe had the Engine generate: whether there is
     * one, its login page and its field kinds, from the mirror – never a
     * value. `revealable`: this user may read the values
     * (`GET /projects/{id}/app-credentials`; the owner, or a share with the
     * environment file's privilege). `dismissed`: this user ticked "Do not
     * show again" in the popup the Client Area shows when the project is
     * opened, so the popup is not offered any more.
     *
     * @param  array{available: bool, login_url: string|null, fields: list<array{kind: string}>}  $credentials
     * @param  array{owned: bool, owner: array{name: string|null, email: string|null}|null, shared_access: list<array<string, mixed>>}  $sharing
     * @param  list<string>  $privileges
     * @return array<string, mixed>
     */
    private function appCredentials(Application $app, Authenticatable $user, array $credentials, array $sharing, array $privileges): array
    {
        return $credentials + [
            'revealable' => $sharing['owned'] || in_array(AppCredentials::PRIVILEGE, $privileges, true),
            'dismissed' => $credentials['available'] && $this->credentialsDismissed($app, $user),
        ];
    }

    /**
     * Whether the user dismissed the project's access details popup: the
     * list's batch while a list is presented, else one query.
     */
    private function credentialsDismissed(Application $app, Authenticatable $user): bool
    {
        if ($this->listDismissed !== null) {
            return isset($this->listDismissed[$app->id]);
        }

        return AppCredentials::dismissed($app, $user);
    }

    /**
     * The top-level keys a websocket notification carries.
     *
     * A whitelist, not a blacklist: the CA's `instanceResource` reads only
     * these and the Echo handlers read `id`, `staging`, `version`,
     * `server_account_id`; the heavy keys (`details`, `server_account_details`,
     * `staging_apps`) are handled separately. Anything added to the full
     * payload later stays out of the socket unless it is listed here.
     *
     * @var list<string>
     */
    private const BROADCAST_KEYS = [
        'id', 'type', 'app_type', 'source', 'name', 'domain', 'url', 'status',
        'display_status', 'status_warnings', 'created_at', 'staging', 'version', 'owned', 'owner', 'shared_access',
        'labels', 'ssl_order_status', 'dir', 'privileges', 'service_id',
        'service_status', 'service_is_trial', 'service_trial_expiry_at',
        'service_created_at', 'server_account_id', 'server_account_status',
        'plans.name', 'hosting_server_type', 'screenshot_time', 'stats',
        'theme_details', 'performance_score', 'backup_details', 'plugin_details',
        'has_automatic_backup', 'automatic_backup_count',
        'needs_recent_backup_warning', 'needs_backup_attention',
        'automatic_backups_editable', 'service_has_dns',
        'service_has_dns_cloudflare', 'service_has_email', 'install_details',
        'import_details', 'diagnostic_mode', 'engine_answering', 'async_status', 'server_settings',
        'plan_settings', 'plan_name', 'plan_upgrade_link', 'dns_settings',
        'onboarding_subdomain', 'host_ip_address', 'host_ipv4_addresses',
        'host_c_names', 'dns_nameservers', 'service_nameservers', 'health_checks',
        'can_auto_updates', 'git_repository', 'supports_admin_sso', 'temp_url',
        'preview_site', 'is_container', 'report_provider_tag_disabled',
        'app_credentials',
    ];

    /**
     * The reduced instance a websocket notification carries.
     *
     * The full payload is 24–33 KB for a staging/push: a staging embeds its
     * parent (with the parent's stagings) and the Engine `details` map is sent
     * twice (`details` and `server_account_details`), past the ~10 KB
     * Pusher/Reverb cap, which drops the broadcast. Keep the keys the CA's
     * Echo handlers read and the keys `instanceResource` needs to rebuild the
     * row without throwing (`url` at Instances.js:144, `server_settings` at
     * Instances.js:318); the staging retry modal also reads the parent's
     * `plan_settings`. The database copy still stores the full payload
     * (`toArray`).
     *
     * @return array<string, mixed>
     */
    public function presentSlim(Application $app, Authenticatable $user): array
    {
        $full = $this->present($app, $user, new Collection);

        /** @var array<string, mixed> $slim */
        $slim = array_intersect_key($full, array_flip(self::BROADCAST_KEYS));

        // The Engine details map is the remaining bulk and is exposed twice;
        // no Echo handler or instanceResource reads it from a notification.
        $slim['details'] = [];
        /** @var array<array-key, mixed> $account */
        $account = is_array($full['server_account_details'] ?? null) ? $full['server_account_details'] : [];
        $slim['server_account_details'] = array_intersect_key(
            $account,
            array_flip(['homedir', 'mysql_db_prefix', 'ip_address', 'username']),
        );

        // A staging inside its parent and the parent inside the staging would
        // each embed the other's full payload; keep the parent only as a slim
        // object the CA's CreateStagingModal can still open.
        $slim['staging_apps'] = [];
        $parent = $app->isStaging() ? $app->stagingOf : null;
        $slim['parent_app'] = $parent instanceof Application ? $this->presentSlim($parent, $user) : null;

        return $slim;
    }

    private static function repoPath(string $repoUrl): string
    {
        $path = parse_url($repoUrl, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : $repoUrl;
    }

    /**
     * The project's labels in the CA shape (`title`, `color`), read from the
     * relation the callers loaded up front.
     *
     * @return list<array{title: string, color: string}>
     */
    private function labels(Application $app): array
    {
        return array_values($app->applicationLabels
            ->map(static fn (ApplicationLabel $label): array => ['title' => $label->title, 'color' => $label->color])
            ->all());
    }

    /**
     * The CA `stats` tiles (CA `Instances.js:146-183`: a falsy
     * `usage` shows `-`, a null `maximum` `∞`, a null block `-` everywhere).
     *
     * Storage is the Engine's stored measurement on the project resource
     * (`disk`, `UserResource::disk()`): `total_bytes`, and `limit_bytes` with
     * -1 for unlimited (null, `Payload::limit()`), both already bytes.
     * Bandwidth is the Engine's measurement of this calendar month on the same
     * resource (`bandwidth`, {@see MeasuredBandwidth}); `{usage: null,
     * maximum: null}` until the Engine measured it. Both are mirrored by the
     * sync, so no Engine call; the block is null when there is neither.
     *
     * @param  array<string, mixed>  $payload  the mirrored Engine project
     * @return array<string, mixed>|null
     */
    private function stats(Application $app, array $payload): ?array
    {
        $bandwidth = MeasuredBandwidth::of($payload);
        if (! is_array($payload['disk'] ?? null) && $bandwidth === null) {
            return null;
        }

        $disk = Payload::object($payload['disk'] ?? null);

        return [
            'storage' => [
                'usage' => Payload::int($disk['total_bytes'] ?? null),
                'maximum' => Payload::limit($disk['limit_bytes'] ?? null),
            ],
            'bandwidth' => $bandwidth ?? ['usage' => null, 'maximum' => null],
            // The Engine has no AWStats visitors on the project; a report
            // provider's 30-day visitors when it has the project's site (old
            // `stats.report_provider_visitors`), else the old default []
            // (CA reads .visitors.unique).
            'visitors' => $this->statistics->summary($app) ?? [],
        ];
    }

    /**
     * `{over_since, suspend_at, suspended, reason, usage_bytes, limit_bytes}`
     * while a disk-limit episode runs; `suspend_at` is null when the admin
     * chose to warn only or the panel suspended it already, `reason` is
     * `disk_limit` while the panel's suspension for the disk holds.
     *
     * @return array{over_since: string|null, suspend_at: string|null, suspended: bool, reason: string|null, usage_bytes: int|null, limit_bytes: int|null}|null
     */
    public static function diskLimit(Application $app): ?array
    {
        if ($app->disk_over_since === null && $app->disk_suspended_at === null) {
            return null;
        }
        $use = DiskUse::of($app);
        // The episode ends on the enforcer's next run (every 15 minutes), but
        // the mirrored measurement may already be back under the limit: a
        // project the panel did not suspend shows no warning and no suspend
        // date for a figure under its limit.
        if ($app->disk_suspended_at === null && $use !== null && ! $use->over()) {
            return null;
        }
        $suspendAt = $app->disk_suspended_at === null ? app(DiskLimitEnforcer::class)->suspendAt($app) : null;

        return [
            'over_since' => $app->disk_over_since?->toIso8601ZuluString(),
            'suspend_at' => $suspendAt?->toIso8601ZuluString(),
            'suspended' => $app->disk_suspended_at !== null,
            'reason' => $app->disk_suspended_at !== null ? DiskLimitEnforcer::REASON : null,
            'usage_bytes' => $use?->usageBytes,
            'limit_bytes' => $use?->limitBytes,
        ];
    }

    /**
     * The `resources` block of the project page: the latest usage sample, the
     * disk measurement, the six limits a client may change and their ceilings,
     * all raw (bytes, MB, cores; -1 is unlimited, null is not set). Read from
     * the mirrored Engine project, so no Engine call; null for a project the
     * sync has not mirrored yet.
     *
     * @return array{usage: array<string, mixed>|null, disk: array<string, mixed>|null, limits: array<string, int|float|null>, ceilings: array<string, int|float|null>}|null
     */
    public function resources(Application $app): ?array
    {
        $payload = $app->engine_payload;
        if (! is_array($payload) || $payload === []) {
            return null;
        }

        // `usage` is null when the Engine's last sample is older than 5 minutes.
        $usage = is_array($payload['usage'] ?? null) ? Payload::object($payload['usage']) : null;
        $disk = is_array($payload['disk'] ?? null) ? Payload::object($payload['disk']) : null;
        $config = Payload::object($payload['config'] ?? null);
        $ceilings = $this->limits->ceilings($app);

        $limits = [];
        $ceilingValues = [];
        foreach (ProjectLimits::KEYS as $key) {
            $limits[$key] = self::number($config[$key] ?? null);
            $ceilingValues[$key] = self::number($ceilings[$key] ?? null);
        }

        return [
            'usage' => $usage === null ? null : [
                'cpu_percent' => self::number($usage['cpu_percent'] ?? null),
                'memory_bytes' => Payload::int($usage['memory_bytes'] ?? null),
                'memory_limit_bytes' => Payload::int($usage['memory_limit_bytes'] ?? null),
                'sampled_at' => Payload::nullableString($usage['sampled_at'] ?? null),
            ],
            'disk' => $disk === null ? null : [
                'total_bytes' => Payload::int($disk['total_bytes'] ?? null),
                'limit_bytes' => Payload::int($disk['limit_bytes'] ?? null),
                'measured_at' => Payload::nullableString($disk['measured_at'] ?? null),
            ],
            'limits' => $limits,
            'ceilings' => $ceilingValues,
        ];
    }

    /**
     * A number from the Engine (int, float or numeric string), keeping whole
     * values as int; null for anything else.
     */
    private static function number(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (! is_string($value) || ! is_numeric($value)) {
            return null;
        }

        return str_contains($value, '.') || stripos($value, 'e') !== false ? (float) $value : (int) $value;
    }

    /**
     * A staging instance carries its parent (with the parent's other stagings),
     * recursion-guarded by depth.
     *
     * @return array<string, mixed>|null
     */
    private function parentApp(Application $app, Authenticatable $user, int $depth): ?array
    {
        if (! $app->isStaging() || $depth > 0) {
            return null;
        }

        $parent = $app->stagingOf;
        if (! $parent instanceof Application) {
            return null;
        }

        // Hand the parent down to its stagings so the push mapping does not
        // query it per staging, and load what the presenter reads from
        // each of them in one query.
        $stagings = $parent->stagings;
        $stagings->each->setRelation('stagingOf', $parent);
        $stagings->loadMissing(['applicationLabels', 'wordpressAsyncStatuses', 'wordpressInstall', 'wordpressImport']);

        return $this->present($parent, $user, $stagings, 1);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function source(Application $app): ?array
    {
        // Source card is a custom (deploy) project concept; WordPress projects
        // do not show it, nor does a classic site with no git source (old
        // `InstanceSourceResource`: only a `git` or `files` install has one).
        if ($app->type === Application::TYPE_WORDPRESS) {
            return null;
        }
        $sourceType = StackDetector::context($app)['source_type'];
        if ($sourceType === null) {
            return null;
        }

        $gitRepo = $app->gitRepositoryUrl();

        return [
            'type' => $sourceType,
            'repo_url' => is_string($gitRepo) && $gitRepo !== '' ? $gitRepo : null,
            'repo_name' => is_string($gitRepo) && $gitRepo !== '' ? basename(self::repoPath($gitRepo)) : null,
            'branch' => $app->gitBranch(),
            'last_deploy' => null,
            'database' => ['present' => false, 'label' => null],
        ];
    }

    /**
     * The CA switches on these keys; map the Engine's `details.async_status`
     * (staging/push) and the panel-owned core update the Engine does not track
     * (`wordpress_async_status` type `core`).
     *
     * @param  array<string, mixed>  $details
     * @param  Collection<int, Application>  $stagings  the app's stagings
     * @return array<string, mixed>
     */
    private function asyncStatus(Application $app, array $details, Collection $stagings): array
    {
        $engine = Payload::object($details['async_status'] ?? null);
        $installation = $this->installationStatus($app, $engine);
        // A core update is panel-owned (the Engine's async_status has no
        // `update` key): pending/finished/failed are already CA values.
        $update = $this->panelAsyncStatus($app, WordPressAsyncStatus::CORE);

        return [
            'installation' => $installation,
            'update' => $update,
            'push_to_live' => $app->isStaging() ? $this->parentPush($app) : null,
            'pull_from_staging' => $app->isStaging() ? null : self::caStatus(Payload::nullableString($engine['push'] ?? null)),
            'push_to_staging' => $app->isStaging() ? null : $this->newestStagingPush($stagings),
        ];
    }

    /**
     * An Engine async status in the CA's words.
     */
    private static function caStatus(?string $value): ?string
    {
        return match ($value) {
            'completed', 'success' => 'finished',
            'in_progress', 'running' => 'in_progress',
            'failed', 'error' => 'failed',
            'pending', 'queued' => 'pending',
            default => null,
        };
    }

    /**
     * The Engine has **no** `async_status.installation` (Models/User.php::
     * mergeAsyncStatus only writes staging/push/source): a live project's
     * installation is its deploys' outcome (`DeployState`). A list (the
     * per-Engine answers are only collected then) may reuse a deploy read a
     * moment ago instead of one Engine call per installing row.
     *
     * A staging shows the Engine's staging-creation status; until the Engine
     * has one, a copy the panel still watches is running. When the Engine
     * dropped the failed destination, the panel-owned marker keeps the
     * retry/delete menu.
     *
     * @param  array<string, mixed>  $engine  the Engine's `details.async_status`
     */
    private function installationStatus(Application $app, array $engine): ?string
    {
        if (! $app->isStaging()) {
            return $this->deploys->installation($app, $this->listAnswering !== null);
        }
        if ($app->staging_create_failed_at !== null) {
            return 'failed';
        }

        return self::caStatus(Payload::nullableString($engine['staging'] ?? null))
            ?? ($app->isStagingCreating() ? 'in_progress' : null);
    }

    /**
     * The Engine keeps one `push` status, on the **target**. Each side maps
     * the target's status, so a reload during a push keeps the source's
     * buttons disabled: a staging source reads its live parent, a live source
     * its newest staging, and the live target its own status
     * (Instances.js:249-260).
     *
     * The parent keeps the outcome of the last push onto it for ever and does
     * not name the staging it came from, so only a push still running says
     * something about this staging's buttons; its end reaches the CA as a
     * notification.
     */
    private function parentPush(Application $staging): ?string
    {
        $parent = $staging->stagingOf;
        $parentPush = $parent instanceof Application ? self::caStatus($this->pushOf($parent)) : null;

        return $parentPush === 'pending' || $parentPush === 'in_progress' ? $parentPush : null;
    }

    /**
     * @param  Collection<int, Application>  $stagings
     */
    private function newestStagingPush(Collection $stagings): ?string
    {
        $newestStaging = $stagings->sortByDesc('id')->first();

        return $newestStaging instanceof Application ? self::caStatus($this->pushOf($newestStaging)) : null;
    }

    /**
     * The Engine `push` status of a mirrored project, raw.
     */
    private function pushOf(Application $application): ?string
    {
        $payload = $application->engine_payload ?? [];
        $details = Payload::object($payload['details'] ?? null);
        $async = Payload::object($details['async_status'] ?? null);

        return Payload::nullableString($async['push'] ?? null);
    }

    /**
     * The panel-owned status of one async row, from the eager-loaded relation
     * when a list loaded it (no N+1) or one query on a detail page.
     */
    private function panelAsyncStatus(Application $app, string $type): ?string
    {
        if ($app->relationLoaded('wordpressAsyncStatuses')) {
            $row = $app->wordpressAsyncStatuses->firstWhere('type', $type);

            return $row?->status;
        }

        return Payload::nullableString(
            WordPressAsyncStatus::query()
                ->where('application_id', $app->id)
                ->where('type', $type)
                ->value('status')
        );
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function gitRepository(Application $app, array $details): array
    {
        // CA: src/components/cards/GitSourceInfoCard.vue:160-161 shows Redeploy only
        // for `connected === true`. An SSH-connected project has no `details.git_repo`
        // (the URL lives in the panel's `git_source`), so use the shared fallback.
        $repoUrl = $app->gitRepositoryUrl();
        $connected = $repoUrl !== null;

        return [
            'connected' => $connected,
            'id' => null,
            'repo_url' => $repoUrl,
            'branch' => $connected && is_string($details['git_branch'] ?? null) ? $details['git_branch'] : null,
            'commits_behind' => null,
            // Panel-owned (the Engine keeps no deploy history on the
            // project).
            'last_deployed_commit_hash' => $app->gitLastCommitHash(),
        ];
    }

    /**
     * homedir, mysql_db_prefix, ip_address, mysql_php_my_admin_sso_host (shared
     * with the service payload) plus the Engine username, for
     * `server_account_details`.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $rawDetails
     * @param  list<string>  $ipv4
     * @return array<string, string>
     */
    private function accountDerived(Application $app, array $config, array $rawDetails, array $ipv4): array
    {
        $username = (string) $app->engine_username;

        return ServerAccountDetails::derive($config, $rawDetails, $ipv4, $username, $app->presentedDomain()) + ['username' => $username];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function ipv4(array $config): array
    {
        $addresses = Payload::object($config['ip_addresses'] ?? null);

        // Only IPv4 literals count (no CIDR range), as in `ServicePresenter`.
        $own = is_array($addresses['ipv4'] ?? null)
            ? array_values(array_filter(
                Payload::strings($addresses['ipv4']),
                static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            ))
            : [];

        // No usable address of its own: the server's (Community only, see the host binding).
        return $own !== [] ? $own : $this->serverIps->addresses();
    }

}
