<?php

namespace App\Support;

use App\Models\User;
use PanelAlpha\ClientArea\Access\Capability;
use PanelAlpha\ClientArea\Access\EditionMode;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Contracts\PreCreatedSites;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceDnsEmail;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Jobs\Sync\SyncEnginesJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\Exceptions\EngineException;

/**
 * The `/home` user's `services` and `hosting` blocks: each hosting service
 * with its hosting accounts (the Engine projects, read from the local mirror
 * only) and the My Server pages the panel offers the user.
 */
final class HomeServices
{
    /** Effectively unlimited plan: the panel sells no plans in Community. */
    private const INSTANCE_LIMIT = PHP_INT_MAX;

    public function __construct(
        private readonly ApplicationRepository $applications,
        private readonly ApplicationSynchronizer $synchronizer,
        private readonly ServiceDirectory $directory,
        private readonly EngineSystemInfo $system,
        private readonly ServiceOnboarding $onboarding,
        private readonly ServiceDnsEmail $dnsEmail,
        private readonly PanelEdition $edition,
        private readonly ClientAreaCapabilities $capabilities,
        private readonly PreCreatedSites $preCreated,
    ) {}

    /**
     * The user's hosting services ({@see ServiceDirectory}): Community's one
     * synthetic service, a paid edition's real ones.
     *
     * @param  list<HostingService>  $hostingServices  the user's services, {@see ServiceDirectory::forUser()}
     * @return list<array<string, mixed>>
     */
    public function services(User $user, array $hostingServices): array
    {
        try {
            // /home never blocks on the Engine: read the
            // local mirror only and let the scheduler refresh it.
            $applications = $this->applications->forUser($user, refresh: false);
        } catch (EngineException $e) {
            // The CA must still boot without the Engine; hosting pages then
            // show an empty service rather than failing /home.
            report($e);
            $applications = collect();
        }

        // "Never synced" = no successful sync() recorded for the Engine (not
        // "no projects"): queue one, never sync inline.
        if (! $this->synchronizer->hasSynced(EngineConnection::DEFAULT_ID)) {
            SyncEnginesJob::dispatch()->onConnection('database');
        }

        $all = array_values($applications->all());
        $services = [];
        foreach ($hostingServices as $service) {
            $services[] = $this->service($service, $this->directory->applicationsOf($service, $all));
        }

        return $services;
    }

    /**
     * The My Server pages the panel offers this user (by `/hosting/<page>`
     * segment) and whether the user switches between services. Usage only for
     * the Community panel's owner (a paid edition's client shares the server);
     * DNS and e-mail only while one of the user's services has such a server.
     *
     * @param  list<HostingService>  $hostingServices
     * @return array{pages: list<string>, service_switcher: bool}
     */
    public function hosting(User $user, array $hostingServices): array
    {
        // `server_metrics` needs nothing of the `/home` `app` block.
        $usage = ! EditionMode::isMultiServer($this->edition->edition())
            && ($this->capabilities->capabilities($user, [])[Capability::SERVER_METRICS] ?? false) === true;
        $pages = $usage ? ['usage', 'containers'] : ['containers'];

        $dns = false;
        $email = false;
        foreach ($hostingServices as $service) {
            $servers = $this->dnsEmail->serviceFields($service);
            $dns = $dns || ($servers['dns_server_enabled'] && $servers['dns_management_enabled']);
            $email = $email || $servers['email_server_enabled'];
        }
        if ($dns) {
            $pages[] = 'dns';
        }
        if ($email) {
            $pages[] = 'email-addresses';
            $pages[] = 'email-forwarders';
        }

        return [
            'pages' => $pages,
            'service_switcher' => count($hostingServices) > 1,
        ];
    }

    /**
     * One service in the old `/home` shape, without the `privileges` key the
     * old payload lacks (the CA reads them from `/services`).
     *
     * `instance_count` counts the projects that take a place of the service's
     * limit: the paid provisioner counts every live project whatever its state
     * (a copy still deploying included) before it refuses one more, so the
     * "count/limit" the copy and onboarding pickers show counts the same.
     * `status` is what the CA's suspended dot, trial banner and active-service
     * lists read; `plan_upgrade_link` is the trial's "Upgrade". `dns_server` is
     * the onboarding's DNS verification: the service's DNS server in the paid
     * product, none in Community. The onboarding fields are the wizard's gate
     * and steps: Community's simple onboarding, the plan's in the paid product.
     *
     * @param  list<Application>  $serviceApplications  the service's projects
     * @return array<string, mixed>
     */
    private function service(HostingService $service, array $serviceApplications): array
    {
        $live = collect($serviceApplications)->reject->isStaging();
        $hostingAccounts = $live
            ->map(fn (Application $app) => $this->hostingAccount($service, $app))
            ->values()
            ->all();
        $ipv4 = $this->serverIpv4($hostingAccounts);
        $onboarding = $this->onboarding->homeFields($service);
        $steps = $this->onboardingSteps($onboarding['onboarding']);

        return [
            'id' => $service->id,
            'plan_id' => null,
            'plan_name' => $service->planName,
            'instance_limit' => $service->projectLimit ?? self::INSTANCE_LIMIT,
            'instance_count' => $live->count(),
            'hosting_accounts' => $hostingAccounts,
            ...self::wizardQuestions($onboarding),
            'ready_site' => $this->hasReadySite($service),
            'choose_theme' => $onboarding['choose_theme'],
            'standard_fields' => $onboarding['standard_fields'],
            'status' => $service->status,
            'plan_upgrade_link' => $service->upgradeLink,
            ...self::wizardThemes($onboarding),
            'onboarding' => $steps,
            'dns_server' => $this->dnsEmail->dnsServer($service),
            'hosting_server' => [
                'ip_v4_addresses' => $ipv4,
            ],
            'is_trial' => $service->isTrial,
            'trial_expiry_at' => $service->trialExpiresAt,
            'create_instance_from_backup_enabled' => self::createFromBackupEnabled($service),
        ];
    }

    /**
     * The addresses of the service's projects, else the Engine's own.
     *
     * @param  array<int, array{ipv4_addresses: list<string>}>  $hostingAccounts
     * @return array<int, string>
     */
    private function serverIpv4(array $hostingAccounts): array
    {
        $ipv4 = collect($hostingAccounts)
            ->flatMap(fn ($account) => $account['ipv4_addresses'])
            ->unique()
            ->values()
            ->all();

        return $ipv4 === [] ? $this->system->ipv4Addresses() : $ipv4;
    }

    /**
     * Free offers a free subdomain of the Engine's sites base, else of the
     * base the Engine names its own projects on; a plan names its own bases
     * (old `getDomainsForSubdomains()`).
     *
     * @param  array<string, mixed>  $steps
     * @return array<string, mixed>
     */
    private function onboardingSteps(array $steps): array
    {
        $steps['subdomain_bases'] ??= $this->system->freeSubdomainBases();

        return $steps;
    }

    /**
     * @param  array<string, mixed>  $onboarding
     * @return array<string, mixed>
     */
    private static function wizardQuestions(array $onboarding): array
    {
        return [
            'install_method' => $onboarding['install_method'],
            'onboarding_mode' => $onboarding['onboarding_mode'],
            'ask_for_domain' => $onboarding['ask_for_domain'],
            'ask_for_site_name' => $onboarding['ask_for_site_name'],
            'ask_for_wordpress_version' => $onboarding['ask_for_wordpress_version'],
            'force_install' => $onboarding['force_install'],
        ];
    }

    /**
     * @param  array<string, mixed>  $onboarding
     * @return array<string, mixed>
     */
    private static function wizardThemes(array $onboarding): array
    {
        return [
            'plan_default_theme' => $onboarding['plan_default_theme'],
            'quick_allow_to_choose_themes' => $onboarding['quick_allow_to_choose_themes'],
            'is_installed_from_template' => $onboarding['is_installed_from_template'],
            'standard_force_template' => $onboarding['standard_force_template'],
        ];
    }

    /** The first WordPress site is made already, so the wizard has no domain to ask for. */
    private function hasReadySite(HostingService $service): bool
    {
        return $this->preCreated->offer($service) !== null;
    }

    /** The wizard's "Create from backup": an owned service whose plan allows it (`/services` has it in `plan_settings`). */
    private static function createFromBackupEnabled(HostingService $service): bool
    {
        return $service->owned && $service->createFromBackupAllowed;
    }

    /**
     * A hosting account is the panel's view of one Engine project. The id is
     * the local applications.id (what /server-accounts/{id} and
     * /projects/{id} both use).
     *
     * @return array{id: int, service_id: int, domain: string|null, details: array<string, mixed>, status: string, host_c_names: mixed, ipv4_addresses: list<string>}
     */
    private function hostingAccount(HostingService $service, Application $app): array
    {
        $payload = $app->engine_payload ?? [];
        $details = Payload::object($payload['details'] ?? null);
        $config = Payload::object($payload['config'] ?? null);

        return [
            'id' => $app->id,
            'service_id' => $service->id,
            // The old `www.`-less domain.
            'domain' => $app->presentedDomain(),
            'details' => $details,
            'status' => $app->status,
            'host_c_names' => $details['host_c_names'] ?? [],
            'ipv4_addresses' => $this->accountIpv4($config),
        ];
    }

    /**
     * @param  array<string, mixed>  $config  Engine project config
     * @return list<string>
     */
    private function accountIpv4(array $config): array
    {
        return Payload::strings(Payload::object($config['ip_addresses'] ?? null)['ipv4'] ?? null);
    }
}
