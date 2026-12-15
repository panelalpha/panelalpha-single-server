<?php

namespace PanelAlpha\Hub\Go;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PanelAlpha\Hub\Contracts\HubInstallation;
use PanelAlpha\Hub\Contracts\HubLicensedInstall;
use PanelAlpha\Hub\Contracts\HubPanel;
use PanelAlpha\Hub\HubClient;
use PanelAlpha\Hub\HubPairing;
use Throwable;

/**
 * The bearer of PanelAlpha Go's catalog API, a token the Hub signs (contract
 * §10), asked for by the panel's install id (`HubClient::goToken()`):
 *
 * - paired: signed, for the pairing; a Hub without `go-token` (404) gets the
 *   signed `credential('go')`;
 * - not paired, with a licence key (the paid editions): unsigned, for the
 *   install id only (the key is never sent); a Hub without `go-token` (404)
 *   gets `licenseCredential()` with the key;
 * - not paired, without a key but with a paid licence bound to the install id
 *   ({@see HubLicensedInstall}, licensing v2): the same unsigned `go-token`;
 *   a Hub without it has nothing else to give;
 * - neither: not connected, and nothing is asked (Community without a pairing).
 *
 * Every panel has an install id (the `app_id` setting, made at the install and
 * on first read when missing), so one that cannot be read means the settings
 * cannot: "try later", never a call without it.
 *
 * It is kept encrypted in the server cache until five minutes before it ends,
 * one entry per path, then asked for again, and never leaves the server.
 */
final class GoToken
{
    /** Ask the Hub again this long before the token ends. */
    public const int REFRESH_MARGIN_SECONDS = 300;

    /**
     * How long a licence (or an unpaired install) the Hub refused is not asked
     * for again: the Hub allows ten such calls a minute, and a refused licence
     * stays refused until someone changes it.
     */
    public const int LICENSE_REFUSAL_SECONDS = 600;

    public function __construct(
        private readonly HubPairing $pairing,
        private readonly HubClient $hub,
        private readonly HubPanel $panel,
    ) {}

    /**
     * Whether the panel has a way to ask for a token: a pairing, a licence
     * key or a paid licence bound to its install id. Reads what the panel
     * keeps only, never the Hub or Go.
     */
    public function canRequest(): bool
    {
        return $this->pairing->isPaired() || $this->licenseKey() !== null || $this->licensedInstall();
    }

    /**
     * @throws GoNotConnected the panel is neither paired nor licensed, the Hub forgot the pairing, or it refused the licence
     * @throws GoUnavailable the Hub did not give a token
     */
    public function get(): string
    {
        $serverId = $this->pairing->serverId();
        if ($serverId !== null && $this->pairing->isPaired()) {
            return $this->paired($serverId);
        }

        $license = $this->licenseKey();
        if ($license !== null) {
            return $this->installed($this->requireAppId(), $license);
        }

        // A licence v2 panel has no key: the Hub knows its paid licence by the
        // install id alone (a Multi panel cannot pair, so it would otherwise
        // always read as "not connected").
        if ($this->licensedInstall()) {
            return $this->installed($this->requireAppId(), null);
        }

        throw new GoNotConnected;
    }

    /**
     * Drop the kept tokens (Go refused one), so the next `get()` asks the Hub:
     * the pairing's, the install's and the licence's, never the pairing itself.
     */
    public function forget(): void
    {
        $serverId = $this->pairing->serverId();
        if ($serverId !== null) {
            Cache::forget(self::cacheKey($serverId));
        }

        $license = $this->licenseKey();
        if ($license !== null) {
            Cache::forget(self::licenseCacheKey($license));
        }
        $appId = $this->appId();
        if ($appId !== null && ($license !== null || $this->licensedInstall())) {
            Cache::forget(self::installCacheKey($appId, $license));
        }
    }

    /**
     * The pairing's token: the signed `go-token` for the install id, the
     * signed `/credential` when the Hub has no `go-token` (404). A 401 on
     * either is "not connected" (the Hub forgot the pairing, which `HubClient`
     * forgets too).
     */
    private function paired(string $serverId): string
    {
        $key = self::cacheKey($serverId);
        $cached = $this->cached($key);
        if ($cached !== null) {
            return $cached;
        }

        $appId = $this->requireAppId();
        $response = $this->ask(fn (): Response => $this->hub->goToken($appId, signed: true));
        if ($response->status() === 401) {
            throw $this->refusal();
        }
        if ($response->status() !== 404) {
            return $this->keep($key, $response);
        }

        $response = $this->ask(fn (): Response => $this->hub->credential('go'));

        if ($response->status() === 401) {
            throw $this->refusal();
        }

        return $this->keep($key, $response);
    }

    /**
     * The Hub's 401 to a signed call: not connected, unless the Hub refused it
     * for this server's clock and the pairing is kept.
     */
    private function refusal(): GoNotConnected|GoUnavailable
    {
        $skew = $this->pairing->isPaired() ? $this->pairing->clockSkew() : null;

        return $skew === null ? new GoNotConnected : new GoUnavailable(HubClient::clockMessage($skew));
    }

    /**
     * The unpaired install's token: the unsigned `go-token` for the install
     * id alone. A 403 (no paid licence the Hub knows for this install on this
     * IP) is "not connected" and remembered for {@see LICENSE_REFUSAL_SECONDS};
     * a 429 or 503 (the Hub's limit, the licence server not answering) and
     * anything else is "try later". A Hub without `go-token` (404) gets the
     * licence key's `/license-credential` instead; a panel without a key (a
     * licence bound to the install id) has no other path then: "try later".
     * The pairing is never touched.
     */
    private function installed(string $appId, ?string $license): string
    {
        $key = self::installCacheKey($appId, $license);
        $cached = $this->cached($key);
        if ($cached !== null) {
            return $cached;
        }

        // A Hub without go-token gave the licence key's token: kept until it
        // ends, so the Hub is not asked for a route it lacks on every call.
        $legacy = $license !== null ? $this->cached(self::licenseCacheKey($license)) : null;
        if ($legacy !== null) {
            return $legacy;
        }

        // A refusal on either path stands for ten minutes; the older one is
        // remembered only when the Hub had no go-token.
        $refused = self::installRefusalKey($appId, $license);
        if (Cache::has($refused) || ($license !== null && Cache::has(self::licenseRefusalKey($license)))) {
            throw new GoNotConnected;
        }

        $response = $this->ask(fn (): Response => $this->hub->goToken($appId, signed: false));

        if ($response->status() === 404) {
            if ($license === null) {
                throw new GoUnavailable('The PanelAlpha Hub gave no Go token (HTTP 404).');
            }

            return $this->licensed($license);
        }

        if ($response->status() === 403) {
            Cache::put($refused, true, self::LICENSE_REFUSAL_SECONDS);

            throw new GoNotConnected;
        }

        return $this->keep($key, $response);
    }

    /**
     * The licence key's path (legacy: a Hub without `go-token`, or a panel
     * without an install id): a 403 (an unknown key, an unpaid licence, another IP)
     * is "not connected" and remembered for {@see LICENSE_REFUSAL_SECONDS}; a
     * 429 or 503 (the Hub's limit, Go not configured, the licence server
     * unreadable) and anything else is "try later". The pairing is never
     * touched.
     */
    private function licensed(string $license): string
    {
        $key = self::licenseCacheKey($license);
        $cached = $this->cached($key);
        if ($cached !== null) {
            return $cached;
        }

        $refused = self::licenseRefusalKey($license);
        if (Cache::has($refused)) {
            throw new GoNotConnected;
        }

        $response = $this->ask(fn (): Response => $this->hub->licenseCredential($license));

        if ($response->status() === 403) {
            Cache::put($refused, true, self::LICENSE_REFUSAL_SECONDS);

            throw new GoNotConnected;
        }

        return $this->keep($key, $response);
    }

    /**
     * A Hub call; no answer at all is "try later".
     *
     * @param  callable(): Response  $call
     *
     * @throws GoUnavailable the Hub could not be reached
     */
    private function ask(callable $call): Response
    {
        try {
            return $call();
        } catch (Throwable $e) {
            throw new GoUnavailable('The PanelAlpha Hub could not be reached.', previous: $e);
        }
    }

    /**
     * The token of a Hub answer, kept until five minutes before it ends.
     *
     * @throws GoUnavailable the answer is not a token
     */
    private function keep(string $key, Response $response): string
    {
        $token = $response->successful() ? $response->json('token') : null;
        $expiresAt = $response->successful() ? $response->json('expires_at') : null;
        if (! is_string($token) || $token === '' || ! is_string($expiresAt)) {
            throw new GoUnavailable('The PanelAlpha Hub gave no Go token (HTTP '.$response->status().').');
        }

        try {
            $ttl = (int) now()->diffInSeconds(Carbon::parse($expiresAt), false) - self::REFRESH_MARGIN_SECONDS;
        } catch (Throwable) {
            $ttl = 0;
        }
        if ($ttl > 0) {
            Cache::put($key, Crypt::encryptString($token), $ttl);
        }

        return $token;
    }

    /** Whether the panel says it holds a paid licence bound to its install id ({@see HubLicensedInstall}). */
    private function licensedInstall(): bool
    {
        try {
            return $this->panel instanceof HubLicensedInstall && $this->panel->hasPaidLicence();
        } catch (Throwable) {
            return false;
        }
    }

    private function licenseKey(): ?string
    {
        $key = trim((string) $this->panel->licenseKey());

        return $key === '' ? null : $key;
    }

    /**
     * The panel's install id, lower-case as the Hub keeps it; null for a panel
     * without {@see HubInstallation} or without an id.
     */
    /**
     * The install id every `go-token` call carries.
     *
     * @throws GoUnavailable the settings that hold it cannot be read
     */
    private function requireAppId(): string
    {
        return $this->appId() ?? throw new GoUnavailable('The panel\'s install id could not be read.');
    }

    private function appId(): ?string
    {
        try {
            $id = $this->panel instanceof HubInstallation ? $this->panel->appId() : null;
        } catch (Throwable) {
            return null;
        }
        $id = strtolower(trim((string) $id));

        return $id === '' ? null : $id;
    }

    /**
     * One entry per pairing: a panel paired again with another account never
     * sends the previous account's token.
     */
    private static function cacheKey(string $serverId): string
    {
        return 'hub:go-token:'.hash('sha256', $serverId);
    }

    /**
     * One entry per licence key: a changed key never sends the previous one's token.
     */
    private static function licenseCacheKey(string $license): string
    {
        return 'hub:go-token:lic:'.hash('sha256', $license);
    }

    /**
     * One entry per install id and licence key (none for a licence bound to
     * the install id): neither a pairing's token nor the key's legacy one, and
     * a changed key asks again.
     */
    private static function installCacheKey(string $appId, ?string $license): string
    {
        return 'hub:go-token:app:'.hash('sha256', $appId."\n".($license ?? ''));
    }

    private static function installRefusalKey(string $appId, ?string $license): string
    {
        return 'hub:go-token:app-refused:'.hash('sha256', $appId."\n".($license ?? ''));
    }

    private static function licenseRefusalKey(string $license): string
    {
        return 'hub:go-token:lic-refused:'.hash('sha256', $license);
    }

    private function cached(string $key): ?string
    {
        $value = Cache::get($key);
        if (! is_string($value)) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            Cache::forget($key);

            return null;
        }
    }
}
