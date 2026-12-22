<?php

namespace PanelAlpha\ClientArea\Hosting;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Api\MysqlApi;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Throwable;

/**
 * A project's preview tunnel: a sibling PanelAlpha Online tunnel on the
 * project's main domain that the browser can reach before DNS points at the
 * server. The Engine expires `preview` tunnels itself, so the panel keeps no
 * tunnel cache: it reads the live preview tunnel from `GET …/tunnels` and
 * creates one only when there is none.
 *
 * A `preview` tunnel targets the main domain: the proxy forwards
 * `Host: <domain>` and rewrites the domain back to the tunnel name in the
 * answer, so any site answers as itself while the browser stays on the tunnel
 * name. A preview without `details.target_domain` forwards its own name, so
 * the panel never reuses one.
 *
 * The preview SSOs swap the SSO URL's host for the tunnel's.
 */
final class PreviewTunnelService
{
    /**
     * The preview tunnel's Engine lifetime in minutes: the old panel's
     * temporary-url duration (the Engine's minimum is 5).
     */
    public const TTL_MINUTES = 15;

    /** Slack over the TTL when a listed preview's lifetime is compared with it. */
    public const LIFETIME_MARGIN_SECONDS = 120;

    /** Extra seconds over the Engine call budget before the per-project lock expires. */
    public const LOCK_MARGIN_SECONDS = 30;

    /** Key-0 refusal the CA shows as an alert when another create holds the lock. */
    public const LOCK_REFUSAL = 'A preview tunnel is already being created for this project. Try again in a moment.';

    /**
     * The old `create_preview_site_failed` text (key 0), answered whenever the
     * temporary domain could not be created.
     */
    public const CREATE_FAILED = 'Could not create temporary site URL';

    /** The Engine's 409 code when it drew no free `preview-<8>` label (`TunnelHostnameUnavailableException::CODE`). */
    private const HOSTNAME_UNAVAILABLE = 'tunnel_hostname_unavailable';

    /**
     * The Engine's 422 `problems[].code` while a tunnel forwards to the main
     * domain a rename would leave behind.
     */
    private const TUNNELS_REFUSAL = 'domain_has_tunnels';

    /**
     * The project's live preview tunnel, created when it has none. The list
     * check and the create run under a per-project lock, so a concurrent
     * request gets a key-0 refusal instead of creating a second tunnel.
     *
     * @return array{hostname: string, valid_until: CarbonImmutable|null}
     *
     * @throws ValidationException no main domain, a held lock, or no free label
     */
    public function tunnel(Application $application): array
    {
        $domain = (string) ($application->domain ?? '');
        if ($domain === '') {
            // The old panel answered the same text when the account had no
            // main domain to attach the temporary domain to.
            throw ValidationException::withMessages([self::CREATE_FAILED]);
        }

        $lock = Cache::lock(self::lockKey($application->id), self::lockSeconds());
        if (! $lock->get()) {
            throw ValidationException::withMessages([self::LOCK_REFUSAL]);
        }

        try {
            $tunnel = $this->liveTunnel($application, $domain) ?? $this->createTunnel($application, $domain);
        } finally {
            $lock->release();
        }
        self::remember($application, $domain, $tunnel);

        return $tunnel;
    }

    /**
     * The preview the project page shows after a reload, so the dialog opens at
     * the live URL as in the old panel. Kept until the Engine expires the
     * tunnel, for the main domain it forwards; no Engine call when a project is listed.
     *
     * @return array{temp_host: string, valid_until: int, url: string}|null
     */
    public static function remembered(Application $application): ?array
    {
        $kept = Cache::get(self::rememberKey($application->id));
        if (! is_array($kept)) {
            return null;
        }
        $hostname = Payload::nullableString($kept['hostname'] ?? null) ?? '';
        $validUntil = Payload::int($kept['valid_until'] ?? null) ?? 0;
        if ($hostname === '' || $validUntil <= now()->getTimestamp()
            || Payload::nullableString($kept['domain'] ?? null) !== (string) ($application->domain ?? '')) {
            return null;
        }

        return [
            'temp_host' => $hostname,
            'valid_until' => $validUntil,
            'url' => self::swapHost($application->siteUrl(), $hostname),
        ];
    }

    /**
     * @param  array{hostname: string, valid_until: CarbonImmutable|null}  $tunnel
     */
    private static function remember(Application $application, string $domain, array $tunnel): void
    {
        $validUntil = $tunnel['valid_until'];
        if ($validUntil === null || ! $validUntil->isFuture()) {
            return;
        }

        Cache::put(self::rememberKey($application->id), [
            'hostname' => $tunnel['hostname'],
            'valid_until' => $validUntil->getTimestamp(),
            'domain' => $domain,
        ], $validUntil);
    }

    /**
     * Drop the remembered preview when its tunnel was deleted, so the project
     * page stops showing a dead URL.
     */
    public static function forget(Application $application, string $hostname): void
    {
        $kept = Cache::get(self::rememberKey($application->id));
        if (is_array($kept) && strcasecmp(Payload::nullableString($kept['hostname'] ?? null) ?? '', $hostname) === 0) {
            Cache::forget(self::rememberKey($application->id));
        }
    }

    private static function rememberKey(int $applicationId): string
    {
        return "user-application:preview-site:{$applicationId}";
    }

    /**
     * phpMyAdmin preview SSO: the Engine token URL served through
     * the project's preview tunnel.
     *
     * @return array{data: array{url: string}}
     */
    public function phpmyadminPreviewSso(Application $application): array
    {
        $tunnel = $this->tunnel($application);

        $token = (new MysqlApi($application->engine()))->phpmyadminSsoToken($application->engineProject());
        $url = Payload::nullableString($token['url'] ?? null) ?? '';

        return ['data' => ['url' => self::swapHost($url, $tunnel['hostname'])]];
    }

    /**
     * Swap a URL's host for the tunnel host the browser can reach before DNS
     * points at the server.
     */
    public static function swapHost(string $url, string $host): string
    {
        $originHost = parse_url($url, PHP_URL_HOST);
        if (! is_string($originHost) || $originHost === '') {
            return $url;
        }

        return Str::replace($originHost, $host, $url);
    }

    /**
     * The per-application lock key that refuses a second concurrent preview
     * tunnel create.
     */
    public static function lockKey(int $applicationId): string
    {
        return "user-application:preview-tunnel:{$applicationId}";
    }

    /**
     * The lock covers two Engine calls (the tunnel list and the create), each
     * with `engine_timeout`, so it must outlast both with a margin or a second
     * request could create a second Engine tunnel.
     */
    public static function lockSeconds(): int
    {
        return 2 * (Payload::int(config('client-area.engine_timeout')) ?? 0) + self::LOCK_MARGIN_SECONDS;
    }

    /**
     * The newest-expiring `preview` tunnel on the main domain whose
     * `valid_until` is still in the future, whose lifetime is the panel's TTL, and which forwards the main domain
     * as Host (compared without case). A `default` tunnel is never served as a
     * temporary preview; a preview without a matching target is stale. A failed
     * list call bubbles, so an Engine hiccup cannot create a second tunnel.
     *
     * @return array{hostname: string, valid_until: CarbonImmutable}|null
     */
    private function liveTunnel(Application $application, string $domain): ?array
    {
        $live = null;
        foreach ((new DomainsApi($application->engine()))->tunnels($application->engineProject(), $domain) as $tunnel) {
            $hostname = Payload::nullableString($tunnel['hostname'] ?? null) ?? '';
            if ($hostname === '' || Payload::nullableString($tunnel['purpose'] ?? null) !== 'preview') {
                continue;
            }

            if (! self::forwardsDomain($tunnel, $domain)) {
                continue;
            }

            $validUntil = self::timestamp($tunnel['valid_until'] ?? null);
            if ($validUntil === null || ! $validUntil->isFuture()) {
                continue;
            }
            // A longer-lived preview was created elsewhere (a REST or MCP `tunnel_create`), not by this service.
            $createdAt = self::timestamp($tunnel['created_at'] ?? null);
            if ($createdAt !== null
                && $validUntil->getTimestamp() - $createdAt->getTimestamp() > self::TTL_MINUTES * 60 + self::LIFETIME_MARGIN_SECONDS) {
                continue;
            }

            if ($live === null || $validUntil->greaterThan($live['valid_until'])) {
                $live = ['hostname' => $hostname, 'valid_until' => $validUntil];
            }
        }

        return $live;
    }

    /**
     * Rename the project's main domain, releasing the panel's preview tunnels
     * only when the Engine refuses the rename because of them.
     *
     * The Engine answers 422 `domain_has_tunnels` while a tunnel still forwards
     * to the old name. Only that refusal releases the previews and retries the
     * rename once. Sending the rename first means a stale mirror or a failed
     * tunnel read cannot abort a rename the Engine accepts, and a rename refused
     * for any other reason keeps the preview link and SSOs. A tunnel of another
     * purpose stays, and the retry's refusal names it.
     *
     * @return array<string, mixed> the Engine's rename answer `data`
     */
    public function renameMainDomain(Application $application, string $domain, string $oldDomain): array
    {
        // Engine: core/app/Http/Controllers/UserController.php:1091 -> UserController::update
        $api = new ProjectsApi($application->engine());

        try {
            return $api->renameDomain($application->engineProject(), $domain);
        } catch (EngineValidationException $e) {
            if (! self::refusesForTunnels($e)) {
                throw $e;
            }
        }

        $this->releasePreviews($application, $oldDomain);
        Cache::forget(self::rememberKey($application->id));

        // The previews are gone: the Engine now accepts the rename or refuses
        // it over a tunnel of another purpose, whose sentence names it.
        return $api->renameDomain($application->engineProject(), $domain);
    }

    /**
     * Whether the Engine's 422 is the tunnel refusal, read from its stable
     * `problems[].code`, never from the English sentence.
     */
    private static function refusesForTunnels(EngineValidationException $e): bool
    {
        return $e->hasProblem(self::TUNNELS_REFUSAL);
    }

    /**
     * Delete the preview tunnels on `$domain` (the panel's own disposable
     * tunnels, never shown to the user as tunnels); a tunnel with any other
     * purpose stays. A 404 for the tunnel or the domain is fine; a failed list
     * read still bubbles.
     */
    public function releasePreviews(Application $application, string $domain): void
    {
        if ($domain === '') {
            return;
        }

        $api = new DomainsApi($application->engine());

        try {
            $tunnels = $api->tunnels($application->engineProject(), $domain);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                throw $e;
            }

            return;
        }

        foreach ($tunnels as $tunnel) {
            $hostname = Payload::nullableString($tunnel['hostname'] ?? null) ?? '';
            if ($hostname === '' || Payload::nullableString($tunnel['purpose'] ?? null) !== 'preview') {
                continue;
            }

            try {
                $api->deleteTunnel($application->engineProject(), $domain, $hostname);
            } catch (EngineRequestException $e) {
                if ($e->engineStatus !== 404) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Whether the tunnel's proxy forwards `$domain` as Host
     * (its `details.target_domain`).
     *
     * @param  array<string, mixed>  $tunnel
     */
    private static function forwardsDomain(array $tunnel, string $domain): bool
    {
        $details = Payload::object($tunnel['details'] ?? null);
        $target = Payload::nullableString($details['target_domain'] ?? null) ?? '';

        return $target !== '' && strcasecmp($target, $domain) === 0;
    }

    /**
     * Create a `preview` tunnel with the panel's TTL. The Engine allocates the
     * `preview-<8>` label and answers 409 `tunnel_hostname_unavailable` when it
     * finds no free one, which the panel shows as the "could not create" refusal.
     *
     * @return array{hostname: string, valid_until: CarbonImmutable|null}
     */
    private function createTunnel(Application $application, string $domain): array
    {
        try {
            $tunnel = (new DomainsApi($application->engine()))->createTunnel(
                $application->engineProject(),
                $domain,
                null,
                purpose: 'preview',
                ttlMinutes: self::TTL_MINUTES,
            );
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 409 && $e->engineCode === self::HOSTNAME_UNAVAILABLE) {
                throw ValidationException::withMessages([self::CREATE_FAILED]);
            }

            throw $e;
        }

        $hostname = Payload::nullableString($tunnel['hostname'] ?? null) ?? '';
        if ($hostname === '') {
            throw ValidationException::withMessages([self::CREATE_FAILED]);
        }

        return ['hostname' => $hostname, 'valid_until' => self::timestamp($tunnel['valid_until'] ?? null)];
    }

    /**
     * The resource's top-level `valid_until` (the Engine-enforced expiry), or
     * null when it is missing or unreadable.
     */
    private static function timestamp(mixed $value): ?CarbonImmutable
    {
        $raw = Payload::nullableString($value);
        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
