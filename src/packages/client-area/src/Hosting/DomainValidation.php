<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\EngineHealth;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\DomainName;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * Panel-side domain checks for the onboarding domain step: syntax, and that
 * the domain is neither already used by another project nor a base domain of
 * one. The TLS/DNS probe lives in {@see DomainProbe}, so this class makes no
 * outbound probes.
 */
final class DomainValidation
{
    /** A top-level domain: letters, or the punycode form of an international one (`xn--p1ai`). */
    public const string TLD = '(?:[a-z]{2,63}|xn--[a-z0-9-]{0,58}[a-z0-9])';

    /** The domain grammar of {@see isValidName()} and the domain requests (at most 229 characters, as the Engine). */
    public const string NAME = '/^(?!:\/\/)(?=.{1,229}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+'.self::TLD.'$/iD';

    public function __construct(
        private readonly EngineResolver $engines,
        private readonly ApplicationRepository $applications,
        private readonly EngineHealth $health,
    ) {}

    /** A name a project already has. */
    public const string IN_USE = 'Domain is already in use.';

    /** The shared base domain of the project's Engine. */
    public const string PLATFORM_BASE = '%s is this server\'s shared base domain, under which projects get their free names, so no project can use it.';

    /** A name above that base domain. */
    public const string ABOVE_PLATFORM_BASE = '%s contains %s, this server\'s shared base domain under which projects get their free names, so no project can use it.';

    /** A new project's name below a name of one of the user's own projects. */
    public const string BELOW_OWN_PROJECT = '%s is under %s, which belongs to another project.';

    /** How long the Engine's base domains are kept before `system/info` is read again. */
    public const int BASES_TTL_SECONDS = 300;

    /**
     * @throws ValidationException
     */
    public function assertAvailable(Authenticatable $user, string $domain): void
    {
        $name = $this->normalize($domain);
        if (! $this->isValidName($name)) {
            throw ValidationException::withMessages(['domain' => ['Invalid domain name.']]);
        }

        // The domains the asking user can see. In Community the user sees every
        // mirrored project, so the subdomain-of rule below never fires.
        $visible = [];
        // Every name of the user's own projects (aliases and addon domains too,
        // as domainsInUse() lists them): a subdomain of one is the user's own.
        // The loop must not reuse `$name`, which holds the asked-for name.
        foreach ($this->applications->forUser($user, refresh: false) as $application) {
            foreach ($application->hostNames() as $hostName) {
                $known = $this->normalize($hostName);
                if ($known !== '') {
                    $visible[$known] = true;
                }
            }
        }

        // The exact-match "taken" check stays a global integrity check: the
        // domain is taken when any user's project already has it, so the source
        // is domainsInUse() and never forUser().
        foreach ($this->applications->domainsInUse() as $known) {
            $known = $this->normalize($known);
            if ($known === '') {
                continue;
            }

            if ($known === $name) {
                throw ValidationException::withMessages(['domain' => [self::IN_USE]]);
            }

            // As in the old panel, the subdomain-of rule only looks at other
            // users' domains, so a domain below one the asking user owns is
            // fine. The Engine's allocated base domains are kept out of the
            // rule by `isAllocatedBase()` below.
            if (isset($visible[$known])) {
                continue;
            }

            if (! str_ends_with($name, '.'.$known)) {
                continue;
            }

            // Only consult the Engine's base domains when the rule would fire:
            // a subdomain of a domain the user cannot see. The allocated base is
            // never a project domain, so a fresh domain makes no Engine call.
            if ($this->isAllocatedBase($known)) {
                continue;
            }

            throw ValidationException::withMessages(['domain' => ['Domain name is not available.']]);
        }
    }

    /**
     * The checks a new project's domain takes on top of {@see assertAvailable()},
     * the ones the Engine makes on create, so the domain step's `validate` and
     * its create agree: not below a name of the user's own projects (unlike an
     * alias or an add-on domain) and no server's shared base domain.
     *
     * @throws ValidationException keyed `domain`
     */
    public function assertFreeForNewProject(Authenticatable $user, string $domain): void
    {
        $this->refuseBelowOwnProjects($user, $domain);
        foreach ($this->answeringEngineIds() as $engineId) {
            $this->refuseBases($domain, $this->basesOf($engineId), 'domain');
        }
    }

    /**
     * @throws ValidationException keyed `domain`
     */
    private function refuseBelowOwnProjects(Authenticatable $user, string $domain): void
    {
        $name = $this->normalize($domain);
        foreach ($this->applications->forUser($user, refresh: false) as $application) {
            foreach ($application->hostNames() as $hostName) {
                $known = $this->normalize($hostName);
                if ($known !== '' && str_ends_with($name, '.'.$known)) {
                    throw ValidationException::withMessages(['domain' => [sprintf(self::BELOW_OWN_PROJECT, $name, $known)]]);
                }
            }
        }
    }

    /**
     * Every Engine's id; with more than one Engine, one whose breaker is open
     * is left out without a call.
     *
     * @return list<int>
     */
    private function answeringEngineIds(): array
    {
        $engineIds = array_values($this->engines->engineIds());
        if (count($engineIds) < 2) {
            return $engineIds;
        }

        return array_values(array_filter($engineIds, fn (int $engineId): bool => ! $this->health->isDown($engineId)));
    }

    /**
     * Refuses the shared base domain of the project's Engine (`sites_base_domain`)
     * and every name above it: once one client's project holds it, the Engine
     * refuses every other project's free name below it and the client's vhost
     * answers for the whole zone. A subdomain of the base stays allowed.
     *
     * @throws ValidationException keyed `$field`
     */
    public function assertNotPlatformBase(Application $application, string $domain, string $field = 'domain'): void
    {
        $this->refuseBases($domain, $this->basesOf((int) $application->engine_id), $field);
    }

    /**
     * @param  list<string>  $bases
     *
     * @throws ValidationException keyed `$field`
     */
    private function refuseBases(string $domain, array $bases, string $field): void
    {
        $name = trim($this->normalize($domain), '.');
        if ($name === '') {
            return;
        }

        foreach ($bases as $base) {
            if ($name === $base) {
                throw ValidationException::withMessages([$field => [sprintf(self::PLATFORM_BASE, $name)]]);
            }
            if (str_ends_with($base, '.'.$name)) {
                throw ValidationException::withMessages([$field => [sprintf(self::ABOVE_PLATFORM_BASE, $name, $base)]]);
            }
        }
    }

    /**
     * The base domains of an Engine, lower-case, read once per
     * {@see BASES_TTL_SECONDS}. A failed read is reported, not cached, and gives
     * no bases: this is only an early refusal and must not turn every domain
     * write into a 500.
     *
     * @return list<string>
     */
    private function basesOf(int $engineId): array
    {
        try {
            $engine = $this->engines->forEngine($engineId);
            $connection = $engine->connection();
            $key = 'client-area:engine-base-domains:'.$connection->id.':'.md5($connection->url);

            $cached = Cache::get($key);
            if (is_array($cached)) {
                return Payload::strings($cached);
            }

            // Engine: core/app/Http/Controllers/SystemController.php:71 (info), :171 (`sites_base_domain`)
            $info = (new SystemApi($engine))->info();
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $bases = [];
        foreach (SystemApi::subdomainBasesFrom($info, '') as $base) {
            $base = trim($this->normalize($base), '.');
            if ($base !== '') {
                $bases[] = $base;
            }
        }
        $bases = array_values(array_unique($bases));
        Cache::put($key, $bases, self::BASES_TTL_SECONDS);

        return $bases;
    }

    /**
     * Whether the known domain is one of the Engines' allocated base domains
     * (`sites_base_domain`), which the old panel also left out of the
     * subdomain-of rule. Only consulted for a domain the asking user cannot
     * see. A failed read degrades to "not a base", so the name is refused
     * rather than accepted and a typing request never becomes a 503.
     *
     * Every Engine has its own bases; with more than one Engine, one whose
     * breaker is open is skipped without a call.
     */
    private function isAllocatedBase(string $known): bool
    {
        foreach ($this->answeringEngineIds() as $engineId) {
            try {
                $info = (new SystemApi($this->engines->forEngine($engineId)))->info();
            } catch (EngineException $e) {
                report($e);

                continue;
            }

            foreach (SystemApi::subdomainBasesFrom($info, '') as $base) {
                if ($known === $this->normalize($base)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The application one of the user's known domains belongs to. The controller
     * passes it to `resolves()`/`addressFor()` so the probe targets that
     * project's own IP, not the shared Engine host. Its addon domains,
     * subdomains and aliases are known domains too.
     *
     * @param  Collection<int, Application>  $applications
     */
    public function ownerOf(string $domain, Collection $applications): ?Application
    {
        $name = $this->normalize($domain);

        return $applications->first(
            fn (Application $application): bool => in_array($name, array_map($this->normalize(...), $application->hostNames()), true),
        );
    }

    /**
     * Validate a domain name (no IP literals) and require it to be one of the
     * user's own domains; returns the normalized name.
     *
     * @param  list<string>  $knownDomains
     *
     * @throws ValidationException
     */
    public function assertKnownDomain(string $domain, array $knownDomains): string
    {
        $name = $this->normalize($domain);
        if (! $this->isValidName($name)) {
            throw ValidationException::withMessages(['domain' => ['Invalid domain name.']]);
        }

        if (! in_array($name, array_map(fn (string $d) => $this->normalize($d), $knownDomains), true)) {
            throw ValidationException::withMessages(['domain' => ['Domain name is not available.']]);
        }

        return $name;
    }

    /**
     * At most 229 characters and a TLD of at most 63, as the Engine
     * requires: it names the vhost file after the domain, staged as
     * `<name>.conf.tmp-<16 hex>` in a 255-byte file name.
     */
    private function isValidName(string $name): bool
    {
        return $name !== ''
            && preg_match(self::NAME, $name) === 1;
    }

    private function normalize(string $domain): string
    {
        return DomainName::withoutWww($domain);
    }
}
