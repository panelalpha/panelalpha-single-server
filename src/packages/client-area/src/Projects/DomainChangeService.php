<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Hosting\EnginePrimaryDomainSwitch;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Hosting\PreviewTunnelService;
use PanelAlpha\ClientArea\Hosting\ProjectDomains;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\ProjectProtectedException;
use PanelAlpha\ClientArea\Events\ProjectDomainChanged;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\DomainName;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Changing a project's main domain. The Engine renames the main domain itself
 * (`PUT /projects/{u} {domain}`); the panel only supplies the subdomain bases
 * and the IPs the CA shows, and runs the old checks first, the panel-wide
 * ones of the domain step included ({@see DomainValidation}): an Engine only
 * knows its own projects, not a domain held on another server.
 */
final class DomainChangeService
{
    /** The look at the project after a rename the Engine did not answer in time: well inside the gateway's 60 s. */
    public const int RENAME_LOOKUP_TIMEOUT_SECONDS = 10;

    /** Longer than a rename the Engine answers slowly (30 s) plus the lookup after it. */
    private const int RENAME_LOCK_SECONDS = 120;

    public function __construct(
        private readonly EngineResolver $engines,
        private readonly PreviewTunnelService $previews,
        private readonly DomainValidation $validation,
        private readonly DomainChangeBusyGuard $busy,
        private readonly ProjectDomains $projectDomains,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function options(Application $application): array
    {
        // One `GET system/info` per request. The Engine names the
        // address `default_ipv4` and has no nameservers.
        $info = $this->system($application)->info();

        $ip = Payload::nullableString($info['default_ipv4'] ?? null);
        $ips = $ip !== null && $ip !== '' ? [$ip] : [];

        return [
            'subdomains' => SystemApi::renameBasesFrom($info),
            'ip_address' => $ips[0] ?? null,
            'ipv4_addresses' => $ips,
            'cdn_dns_records' => [],
            'nameservers' => [],
            'order_domain_link' => '',
        ];
    }

    /**
     * @throws ValidationException
     */
    /**
     * @return string the new domain, for the activity-log payload
     *
     * @throws ValidationException
     */
    public function changeToDomain(Application $application, string $domain, Authenticatable $user): string
    {
        app(DeployState::class)->refuseWhileInstalling($application, 'domain');
        $domain = strtolower(trim($domain));

        if (! $this->isHostname($domain)) {
            throw ValidationException::withMessages(['domain' => ['Invalid domain name.']]);
        }
        if ($this->isCurrent($application, $domain)) {
            return $domain;
        }
        if ($this->isBlocked($domain)) {
            throw ValidationException::withMessages(['domain' => ['Domain name is not available.']]);
        }
        app(PlanDomainGuard::class)->assertProjectAllows($application, [$domain]);
        app(PlanDomainGuard::class)->assertProjectZoneFree($application, $domain);
        $this->assertAvailable($domain, $user);

        $this->changeDomain($application, $domain);

        return $domain;
    }

    /**
     * @return string the new `subdomain.domain`, for the activity-log payload
     *
     * @throws ValidationException
     */
    public function changeToSubdomain(Application $application, string $subdomain, string $domain, Authenticatable $user): string
    {
        app(DeployState::class)->refuseWhileInstalling($application, 'domain');
        $subdomain = strtolower(trim($subdomain));
        $domain = strtolower(trim($domain));

        // The base must be one of the bases the Engine renames onto (old plan
        // `getDomainsForSubdomains()`; never panelalpha.online, which the
        // Engine refuses for a main domain).
        $bases = SystemApi::renameBasesFrom($this->system($application)->info());
        if (! in_array($domain, $bases, true)) {
            throw ValidationException::withMessages(['domain' => ['Domain name is not available.']]);
        }
        if ($this->isBlocked($subdomain)) {
            throw ValidationException::withMessages(['subdomain' => ['Domain name is not available.']]);
        }

        $full = $subdomain.'.'.$domain;
        if (! $this->isHostname($full)) {
            throw ValidationException::withMessages(['subdomain' => ['Invalid domain name.']]);
        }
        if ($this->isCurrent($application, $full)) {
            return $full;
        }
        app(PlanDomainGuard::class)->assertProjectAllows($application, [$full], 'subdomain');
        app(PlanDomainGuard::class)->assertProjectZoneFree($application, $full, 'subdomain');
        $this->assertAvailable($full, $user, 'subdomain');

        $this->changeDomain($application, $full);

        return $full;
    }

    /**
     * One main-domain change of a project at a time: two concurrent renames
     * would leave several `type: main` rows on the Engine. The second is
     * refused with 409, under the lock the primary-domain switch and an
     * import's start take too.
     *
     * @throws ValidationException
     */
    public function changeDomain(Application $application, string $domain): void
    {
        $lock = Cache::lock(EnginePrimaryDomainSwitch::lockKey($application->id), self::RENAME_LOCK_SECONDS);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['domain' => [EnginePrimaryDomainSwitch::BUSY_REFUSAL]])->status(409);
        }

        try {
            $this->changeDomainLocked($application, $domain);
        } finally {
            $lock->release();
        }
    }

    private function changeDomainLocked(Application $application, string $domain): void
    {
        // An import recorded since the first check would read the main domain mid-rename.
        app(DeployState::class)->refuseWhileInstalling($application->refresh(), 'domain');
        $this->assertRenamable($application, $domain);
        $oldDomain = Payload::nullableString($application->domain);

        $renamed = $this->renameOnEngine($application, $domain, (string) $oldDomain);
        $newDomain = Payload::nullableString($renamed['domain'] ?? null) ?? $domain;
        $application->domain = $newDomain;
        $application->save();
        $this->projectDomains->recordRenamedMain($application, $oldDomain, $newDomain);

        ProjectDomainChanged::dispatch($application, $oldDomain, $newDomain);
    }

    /**
     * The Engine renames to the name as given and adds a `www` alias to it, so
     * a `www.` name would become the main domain with a `www.www.` alias. A
     * protected project, and a WordPress one the Engine is busy with, are
     * refused before any Engine write.
     *
     * @throws ValidationException
     */
    private function assertRenamable(Application $application, string $domain): void
    {
        if (str_starts_with($domain, 'www.')) {
            throw ValidationException::withMessages(['domain' => ["Domain cannot start with 'www.'"]]);
        }
        ProjectProtectedException::throwIfProtected($application->engineProject());
        $this->busy->refuseWhileBusy($application);
    }

    /**
     * The Engine's synchronous, authoritative answer to the rename. It refuses
     * the rename with `domain_has_tunnels` while a preview tunnel forwards to
     * the old main domain; only that refusal releases the panel's previews and
     * retries once. The Engine may finish a rename after the panel's 30 s
     * timeout: a project it already shows on the new domain was renamed,
     * anything else keeps the 503.
     *
     * @return array<string, mixed>
     */
    private function renameOnEngine(Application $application, string $domain, string $oldDomain): array
    {
        try {
            return $this->previews->renameMainDomain($application, $domain, $oldDomain);
        } catch (EngineUnavailableException $e) {
            $renamed = $e->answeredTooSlowly() ? $this->renamedMeanwhile($application, $domain) : null;

            return $renamed ?? throw $e;
        }
    }

    /**
     * The Engine's project when it is on `$domain` now, else null (or when
     * the look fails too).
     *
     * @return array<string, mixed>|null
     */
    private function renamedMeanwhile(Application $application, string $domain): ?array
    {
        try {
            // Engine: core/app/Http/Controllers/UserController.php -> UserController::show
            $project = (new ProjectsApi($application->engine()->withTimeout(self::RENAME_LOOKUP_TIMEOUT_SECONDS)))->show($application->engineProject());
        } catch (EngineException) {
            return null;
        }

        return strtolower(Payload::nullableString($project['domain'] ?? null) ?? '') === $domain ? $project : null;
    }

    /**
     * The domain step's checks (`GET …/domains/validate`, the create): taken by
     * any project on any Engine, or below another user's domain.
     *
     * @throws ValidationException
     */
    private function assertAvailable(string $domain, Authenticatable $user, string $field = 'domain'): void
    {
        try {
            $this->validation->assertAvailable($user, $domain);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([$field => $e->errors()['domain'] ?? ['Domain name is not available.']]);
        }
    }

    /**
     * A project saved with the domain it has changes nothing: a rename to the
     * same name would delete the domain's DNS zone and make it again, without
     * the records the client added.
     */
    private function isCurrent(Application $application, string $domain): bool
    {
        return $domain === DomainName::of((string) $application->domain);
    }

    private function isHostname(string $domain): bool
    {
        return filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function isBlocked(string $name): bool
    {
        /** @var list<string> $blacklist */
        $blacklist = (array) config('client-area.subdomains_blacklist', []);

        return $blacklist !== [] && Str::is($blacklist, $name);
    }

    private function system(Application $application): SystemApi
    {
        // The project's own Engine, not the default one.
        return new SystemApi($this->engines->forEngine($application->engine_id));
    }
}
