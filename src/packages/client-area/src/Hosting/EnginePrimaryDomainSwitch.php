<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\PrimaryDomainSwitcher;
use PanelAlpha\ClientArea\Events\ProjectDomainChanged;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\DeployState;
use PanelAlpha\ClientArea\Projects\DomainChangeBusyGuard;
use PanelAlpha\ClientArea\Projects\DeployWatch;
use PanelAlpha\ClientArea\Support\DomainName;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * Make an addon domain the project's primary domain with the Engine's own
 * switch (`PUT /projects/{p}/domains/{d}` with `main: true`). The old main
 * domain stays an addon, and both keep their settings, certificates and
 * tunnels. A container project is redeployed so its app learns the new
 * address; that task is followed in the background.
 */
final class EnginePrimaryDomainSwitch implements PrimaryDomainSwitcher
{
    /** The Engine serves a PanelAlpha Online name only through its tunnel. */
    public const string ONLINE_TARGET_REFUSAL = 'A PanelAlpha Online address is served only through its tunnel, and this one has none, so it cannot be the project\'s main domain. Use Change Domain to move the project to a domain of your own.';

    public const string CONTAINER_ONLY_REFUSAL = 'This server cannot make another domain the primary domain of this project yet. Use Change Domain to move the project to the new domain.';

    /** The project is opened over HTTPS on its main domain, which such a domain does not serve. */
    public const string SSL_OFF_REFUSAL = 'This domain has SSL turned off, so it cannot be the project\'s primary domain.';

    public const string HOST_DOMAIN_REFUSAL = 'This domain is the server\'s own name, and the server operator has not allowed this project to use it.';

    /** Engine refusal codes (`MainDomainSwitch`, `HostDomain::CLAIM_REFUSED`) and the panel's answer to each. */
    private const array REFUSALS = [
        'main_domain_switch_not_addon' => 'Invalid domain type.',
        'main_domain_switch_container_only' => self::CONTAINER_ONLY_REFUSAL,
        'host_domain_not_allowed' => self::HOST_DOMAIN_REFUSAL,
    ];

    public const string BUSY_REFUSAL = 'The primary domain of this project is already being changed. Try again in a moment.';

    private const int LOCK_SECONDS = 120;

    private const string NOTIFY_FINISHED = 'user.instance.redeploy_finished';

    private const string NOTIFY_FAILED = 'user.instance.redeploy_failed';

    public function __construct(
        private readonly DeployState $deploys,
        private readonly DomainChangeBusyGuard $busy,
    ) {}

    /**
     * @throws ValidationException
     */
    public function switch(Application $application, string $domain): void
    {
        // The Engine answers a second `main: true` with 200, so without the lock two
        // concurrent requests would both pass the checks and both fire the event.
        $lock = Cache::lock(self::lockKey($application->id), self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['domain' => [self::BUSY_REFUSAL]])->status(409);
        }

        try {
            $this->busy->refuseWhileBusy($application);
            $this->switchLocked($application, $domain);
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether the Engine's domain list shows $domain as the main domain, read
     * with {@see ServerAccountService}'s short lookups (they stay under nginx's
     * 60 s after the ordinary 30 s call).
     */
    private static function listedAsMain(Application $application, string $domain): bool
    {
        $lookup = new DomainsApi($application->engine()->withTimeout(ServerAccountService::ACCOUNT_LOOKUP_TIMEOUT_SECONDS));

        return EngineLookups::first(
            static fn (): bool => self::isMainIn($lookup->domains($application->engineProject()), $domain),
            ServerAccountService::ACCOUNT_LOOKUPS,
            ServerAccountService::ACCOUNT_LOOKUP_PAUSE_SECONDS,
        ) ?? false;
    }

    /**
     * @param  list<array<string, mixed>>  $domains
     */
    private static function isMainIn(array $domains, string $domain): bool
    {
        foreach ($domains as $row) {
            if (strcasecmp(Payload::string($row['domain'] ?? null), $domain) === 0) {
                return ($row['type'] ?? null) === 'main';
            }
        }

        return false;
    }

    public static function lockKey(int $applicationId): string
    {
        return "primary-domain:{$applicationId}";
    }

    /**
     * @throws ValidationException
     */
    private function switchLocked(Application $application, string $domain): void
    {
        $api = new DomainsApi($application->engine());
        ['target' => $target, 'main' => $main] = $this->switchableDomains($api->domains($application->engineProject()), $domain);
        $this->refuseUnservedOnlineTarget($application, $api, $domain);

        $response = $this->requestSwitch($application, $api, $domain, $this->switchParams($application, $target, $main));

        $this->recordMainDomain($application, $domain);
        $this->followRedeploy($application, $response);

        ProjectDomainChanged::dispatch($application, Payload::string($main['domain'] ?? ''), $domain, oldDomainKept: true);
    }

    /**
     * The addon to promote and the current main domain, or the old panel's
     * refusal when the switch cannot be made.
     *
     * @param  list<array<string, mixed>>  $domains
     * @return array{target: array<string, mixed>, main: array<string, mixed>}
     *
     * @throws ValidationException
     */
    private function switchableDomains(array $domains, string $domain): array
    {
        $target = null;
        $main = null;
        foreach ($domains as $candidate) {
            if (DomainName::of(Payload::string($candidate['domain'] ?? null)) === $domain) {
                $target = $candidate;
            }
            if (($candidate['type'] ?? null) === 'main') {
                $main = $candidate;
            }
        }

        if ($target === null) {
            throw ValidationException::withMessages(['domain' => ['Invalid domain']]);
        }
        if (($target['type'] ?? null) === 'main') {
            throw ValidationException::withMessages(['The selected domain is already the primary domain.']);
        }
        if (($target['type'] ?? null) !== 'addon') {
            throw ValidationException::withMessages(['Invalid domain type.']);
        }
        if ((bool) (Payload::object($target['details'] ?? null)['ssl_disabled'] ?? false)) {
            throw ValidationException::withMessages(['domain' => [self::SSL_OFF_REFUSAL]]);
        }
        if ($main === null) {
            throw ValidationException::withMessages(['Main Domain not found on the hosting account.']);
        }

        return ['target' => $target, 'main' => $main];
    }

    /**
     * A PanelAlpha Online name answers only through a tunnel of its own name:
     * the project's Online address keeps it when another domain becomes the
     * main one, so it can be the main domain again. An Online name added as a
     * plain addon has none and would serve nothing.
     *
     * @throws ValidationException
     */
    private function refuseUnservedOnlineTarget(Application $application, DomainsApi $api, string $domain): void
    {
        if (! SystemApi::inOnlineZone($domain)) {
            return;
        }

        foreach ($api->tunnels($application->engineProject(), $domain) as $tunnel) {
            if (strcasecmp(Payload::string($tunnel['hostname'] ?? null), $domain) === 0) {
                return;
            }
        }

        throw ValidationException::withMessages(['domain' => [self::ONLINE_TARGET_REFUSAL]]);
    }

    /**
     * A redirect the addon had (often to the old main domain) would send the
     * site's own URL away, so the switch turns it off.
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $main
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function switchParams(Application $application, array $target, array $main): array
    {
        $params = ['main' => true] + $this->siteRoot($application, $target, $main);

        $redirects = (bool) (Payload::object($target['details'] ?? null)['redirect_enabled'] ?? false);
        if ($redirects) {
            $params['redirect_enabled'] = false;
        }

        return $params;
    }

    /**
     * The Engine's answer, or null when it took the switch and answered too
     * slowly: a switch its list already shows is done, so a retry does not
     * swap the domains back. Otherwise the timeout stands.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function requestSwitch(Application $application, DomainsApi $api, string $domain, array $params): ?Response
    {
        try {
            return $api->updateDomain($application->engineProject(), $domain, $params);
        } catch (EngineValidationException $e) {
            throw self::refusal($e) ?? $e;
        } catch (EngineUnavailableException $e) {
            if (! $e->answeredTooSlowly() || ! self::listedAsMain($application, $domain)) {
                throw $e;
            }

            return null;
        }
    }

    private function recordMainDomain(Application $application, string $domain): void
    {
        $application->domain = $domain;
        $payload = $application->engine_payload;
        if (is_array($payload) && array_key_exists('domain', $payload)) {
            $payload['domain'] = $domain;
            $application->engine_payload = $payload;
        }
        $application->save();
    }

    private function followRedeploy(Application $application, ?Response $response): void
    {
        $task = $response === null ? null : Payload::int($response->json('redeploy_task.id'));
        if ($task === null) {
            return;
        }

        $this->deploys->follow(
            $application,
            $task,
            new DeployWatch(self::NOTIFY_FINISHED, self::NOTIFY_FAILED),
            DeployState::sourceType($application, null),
        );
    }

    /**
     * A classic site lives in the main domain's document root, and the Engine
     * keeps each domain's own root, so the promoted addon is pointed at it.
     * A container project's domains proxy to its app and have no root to move.
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $main
     * @return array{document_root?: string}
     *
     * @throws ValidationException
     */
    private function siteRoot(Application $application, array $target, array $main): array
    {
        if ($application->isContainer()) {
            return [];
        }

        $targetRoot = Payload::string(Payload::object($target['details'] ?? null)['document_root'] ?? '');
        $siteRoot = Payload::string(Payload::object($main['details'] ?? null)['document_root'] ?? '');
        if ($targetRoot === '' || $targetRoot === '/' || $siteRoot === '' || $siteRoot === '/') {
            throw ValidationException::withMessages(['Invalid document root directory.']);
        }

        return $targetRoot === $siteRoot ? [] : ['document_root' => $siteRoot];
    }

    private static function refusal(EngineValidationException $e): ?ValidationException
    {
        foreach ($e->problems as $problem) {
            $message = self::REFUSALS[Payload::nullableString($problem['code'] ?? null) ?? ''] ?? null;
            if ($message !== null) {
                return ValidationException::withMessages(['domain' => [$message]]);
            }
        }

        return null;
    }
}
