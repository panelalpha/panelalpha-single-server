<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\PrimaryDomainSwitcher;
use PanelAlpha\ClientArea\Events\ProjectDomainChanged;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\DeployState;
use PanelAlpha\ClientArea\Projects\DeployWatch;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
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
    /** The Engine serves a PanelAlpha Online name only as a tunnel. */
    public const string ONLINE_TARGET_REFUSAL = 'A PanelAlpha Online address is served through the proxy as a tunnel, so it cannot be the project\'s main domain. Use Change Domain to move the project to a domain of your own.';

    public const string CONTAINER_ONLY_REFUSAL = 'This server cannot make another domain the primary domain of this project yet. Use Change Domain to move the project to the new domain.';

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

    public function __construct(private readonly DeployState $deploys) {}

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
        for ($look = 1; $look <= ServerAccountService::ACCOUNT_LOOKUPS; $look++) {
            try {
                foreach ($lookup->domains($application->engineProject()) as $row) {
                    if (strcasecmp(Payload::string($row['domain'] ?? null), $domain) === 0) {
                        return ($row['type'] ?? null) === 'main';
                    }
                }

                return false;
            } catch (EngineException) {
                // As busy as the write was: the next look may get through.
            }
            if ($look < ServerAccountService::ACCOUNT_LOOKUPS) {
                Sleep::sleep(ServerAccountService::ACCOUNT_LOOKUP_PAUSE_SECONDS);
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

        $target = null;
        $main = null;
        foreach ($api->domains($application->engineProject()) as $candidate) {
            if (($candidate['domain'] ?? null) === $domain) {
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
        if (SystemApi::inOnlineZone($domain)) {
            throw ValidationException::withMessages(['domain' => [self::ONLINE_TARGET_REFUSAL]]);
        }
        if ($main === null) {
            throw ValidationException::withMessages(['Main Domain not found on the hosting account.']);
        }

        $oldMain = Payload::string($main['domain'] ?? '');
        $params = ['main' => true] + $this->siteRoot($application, $target, $main);

        // A redirect the addon had (often to the old main domain) would send the site's own URL away.
        if ((bool) (Payload::object($target['details'] ?? null)['redirect_enabled'] ?? false)) {
            $params['redirect_enabled'] = false;
        }

        try {
            $response = $api->updateDomain($application->engineProject(), $domain, $params);
        } catch (EngineValidationException $e) {
            throw self::refusal($e) ?? $e;
        } catch (EngineUnavailableException $e) {
            // The Engine took the switch and answered too slowly: a switch its
            // list already shows is done, so a retry does not swap the domains
            // back. Otherwise the timeout stands.
            if (! $e->answeredTooSlowly() || ! self::listedAsMain($application, $domain)) {
                throw $e;
            }
            $response = null;
        }

        $application->domain = $domain;
        $payload = $application->engine_payload;
        if (is_array($payload) && array_key_exists('domain', $payload)) {
            $payload['domain'] = $domain;
            $application->engine_payload = $payload;
        }
        $application->save();

        $task = $response === null ? null : Payload::int($response->json('redeploy_task.id'));
        if ($task !== null) {
            $this->deploys->follow(
                $application,
                $task,
                new DeployWatch(self::NOTIFY_FINISHED, self::NOTIFY_FAILED),
                DeployState::sourceType($application, null),
            );
        }

        ProjectDomainChanged::dispatch($application, $oldMain, $domain);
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
