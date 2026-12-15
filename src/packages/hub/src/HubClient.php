<?php

namespace PanelAlpha\Hub;

use Carbon\CarbonInterval;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PanelAlpha\Hub\Contracts\HubHost;
use PanelAlpha\Hub\Contracts\HubInstallation;
use PanelAlpha\Hub\Contracts\HubPanel;

/**
 * Calls to PanelAlpha Hub; the wire contract is `docs/hub-connect-contract.md`.
 *
 * Uses the plain Http client on purpose: nothing here logs request or response
 * bodies, and device_code / server_secret must never be logged. Redirects are
 * never followed.
 */
final class HubClient
{
    private const int TIMEOUT = 15;

    private const int POLL_TIMEOUT = 5;

    /**
     * The Hub's cap on one item of the report's `apps`, in bytes of JSON,
     * containers included. 500 such items stay below its 6 MB per report.
     */
    private const int MAX_APP_BYTES = 12288;

    /** The Hub's `X-Timestamp` window (300 s) less a minute. */
    private const int CLOCK_TOLERANCE = 240;

    public function __construct(
        private readonly HubPairing $pairing,
        private readonly HubPanel $panel,
    ) {}

    /**
     * POST /api/panel/v1/connect-requests, with the panel's `app_id` when it
     * names one (§2).
     */
    public function createConnectRequest(string $adminUrl): Response
    {
        return $this->unsigned('api/panel/v1/connect-requests', $this->withAppId([
            'product' => $this->panel->product(),
            'panel' => [
                'version' => $this->panel->version(),
                'admin_url' => $adminUrl,
                'hostname' => $this->panel->hostname($adminUrl),
                'ip' => $this->panel->ip(),
            ],
            'license_key' => $this->panel->licenseKey(),
        ]));
    }

    /**
     * POST /api/panel/v1/install-codes/claim (contract 1.7): the installer's
     * `--hub-code`, turned into the pairing. `email` is the admin the install
     * was made for; the Hub accepts the code only for its creator's email.
     * `app_id` as in the connect request.
     */
    public function claimInstallCode(string $code, string $email, string $adminUrl): Response
    {
        return $this->unsigned('api/panel/v1/install-codes/claim', $this->withAppId([
            'code' => $code,
            'email' => $email,
            'product' => $this->panel->product(),
            'panel' => [
                'version' => $this->panel->version(),
                'admin_url' => $adminUrl,
                'hostname' => $this->panel->hostname($adminUrl),
                'ip' => $this->panel->ip(),
            ],
        ]));
    }

    /**
     * @param  float  $maxSeconds  time left in the caller's poll budget; the timeout is capped at it (1 s floor)
     */
    public function pollConnectRequest(string $deviceCode, float $maxSeconds = self::POLL_TIMEOUT): Response
    {
        $timeout = min((float) self::POLL_TIMEOUT, max(1.0, $maxSeconds));

        return $this->unsigned('api/panel/v1/connect-requests/poll', ['device_code' => $deviceCode], $timeout);
    }

    public function cancelConnectRequest(string $deviceCode): Response
    {
        return $this->unsigned('api/panel/v1/connect-requests/cancel', ['device_code' => $deviceCode]);
    }

    /**
     * Signed POST /api/panel/v1/report. A 401 means the Hub no longer knows
     * this pairing, so it is forgotten (not when the clocks differ, see
     * `refusedOrKept()`).
     */
    public function report(): Response
    {
        $body = $this->withAppId([
            'apps' => array_map(self::fitApp(...), $this->panel->apps()),
            'panel_version' => $this->panel->version(),
            // Both products accept Hub login tickets (contract §5).
            'admin_sso_supported' => true,
            'admin_url' => $this->reportedAdminUrl(),
            'product' => $this->panel->product(),
        ]);
        // What the Hub shows for a connected Engine, when the panel can read it.
        $usage = $this->panel->resourceUsage();
        if ($usage !== null) {
            $body['resource_usage'] = $usage;
        }
        $engineVersion = $this->panel->engineVersion();
        if ($engineVersion !== null && $engineVersion !== '') {
            $body['engine_version'] = $engineVersion;
        }
        $host = $this->panel instanceof HubHost ? $this->panel->host() : null;
        if ($host !== null) {
            $body['host'] = $host;
        }

        return $this->refusedOrKept($this->signed('api/panel/v1/report', $body));
    }

    /**
     * Signed POST /api/panel/v1/events (§6a): a batch of at most 200 monitoring
     * events. A 401 means the Hub no longer knows this pairing, so it is
     * forgotten, as in `report()`.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function events(array $events): Response
    {
        return $this->refusedOrKept($this->signed('api/panel/v1/events', ['events' => $events]));
    }

    /**
     * An app item within the Hub's 12 KB per app: it refuses the whole report
     * (422) for a bigger one. The last containers go first, one by one, so the
     * ones the item keeps are the same from one report to the next; then the
     * details, the least needed first, down to the keys every panel sends.
     *
     * @param  array<string, mixed>  $app
     * @return array<string, mixed>
     */
    public static function fitApp(array $app): array
    {
        /** @var mixed $containers */
        $containers = $app['containers'] ?? null;
        if (is_array($containers)) {
            while ($containers !== [] && ! self::fits($app)) {
                array_pop($containers);
                $app['containers'] = $containers;
            }
        }
        foreach (['containers', 'disk', 'usage', 'allocation', 'framework'] as $key) {
            if (self::fits($app)) {
                break;
            }
            unset($app[$key]);
        }

        return $app;
    }

    /**
     * Measured as the Hub measures it: PHP's default JSON, escaped slashes and
     * unicode, every key counted (the Hub stores only the ones it knows).
     *
     * @param  array<string, mixed>  $app
     */
    private static function fits(array $app): bool
    {
        return strlen((string) json_encode($app)) <= self::MAX_APP_BYTES;
    }

    /**
     * Signed POST /api/panel/v1/credential (§10): a short-lived token the Hub
     * signs for another PanelAlpha service, `{"token", "expires_at"}`. The
     * purpose `go` is the bearer of PanelAlpha Go's catalog API (legacy for
     * GO!: a Hub without `goToken()`, or a panel without an install id). A 401 means the
     * Hub no longer knows this pairing, so it is forgotten, as in `report()`.
     */
    public function credential(string $purpose): Response
    {
        return $this->refusedOrKept($this->signed('api/panel/v1/credential', ['purpose' => $purpose]));
    }

    /**
     * Unsigned POST /api/panel/v1/license-credential (§10, legacy): the Go
     * token of a panel that is not paired, for its licence key,
     * `{"token", "expires_at"}`; asked only when the Hub has no `goToken()` or
     * the panel has no install id.
     * The Hub answers 403 alike for an unknown key, an unpaid licence and a
     * licence bound to another IP. Unlike `credential()`, a refusal never
     * forgets the pairing: the licence is not the pairing.
     */
    public function licenseCredential(string $key): Response
    {
        return $this->unsigned('api/panel/v1/license-credential', ['purpose' => 'go', 'license_key' => $key]);
    }

    /**
     * POST /api/panel/v1/go-token (§10): the GO! token for the panel's install
     * id, `{"token", "expires_at", "plan"}`, sent lower-case.
     *
     * - Signed (`$signed`, a paired panel, headers as `report()`): the
     *   pairing's plan. A 401 means the Hub no longer knows this pairing, so
     *   it is forgotten, as in `credential()`.
     * - Unsigned (a panel that is not paired): a paid token only for an
     *   install the Hub's licence server knows as paid on the calling IP,
     *   else 403. No licence key is sent, and, as in `licenseCredential()`,
     *   no answer ever forgets the pairing.
     *
     * A Hub without the route answers 404; the caller then asks the older
     * `credential()` or `licenseCredential()`.
     */
    public function goToken(string $appId, bool $signed): Response
    {
        $body = ['app_id' => strtolower(trim($appId))];
        if (! $signed) {
            return $this->unsigned('api/panel/v1/go-token', $body);
        }

        return $this->refusedOrKept($this->signed('api/panel/v1/go-token', $body));
    }

    /**
     * Signed POST /api/panel/v1/ai-key (§12): this pairing's PanelAlpha AI key,
     * `{"key", "base_url", "models", "default_model", "limits", …}`. The Hub
     * answers the key it already issued unless `$rotate` asks for a new one
     * (the stored key was refused). 403 means the account gets none. A 401
     * forgets the pairing, as in `credential()`.
     */
    public function aiKey(bool $rotate = false): Response
    {
        return $this->refusedOrKept($this->signed('api/panel/v1/ai-key', ['rotate' => $rotate]));
    }

    /**
     * Signed POST /api/panel/v1/ai-key/usage (§12): what the account spent of
     * its PanelAlpha AI budget, `{"spent_usd", "budget_usd", "resets_at"}`.
     */
    public function aiKeyUsage(): Response
    {
        return $this->refusedOrKept($this->signed('api/panel/v1/ai-key/usage', []));
    }

    /**
     * A signed call's answer. A 401 forgets the pairing, unless the Hub's own
     * clock (its `Date` header) is so far from this server's that the Hub
     * refused the `X-Timestamp`: it answers that with the same bare 401 as an
     * unknown server, and a host clock that is corrected later would otherwise
     * leave the panel disconnected for good. The difference is kept to show
     * until a signed call goes through again.
     */
    private function refusedOrKept(Response $response): Response
    {
        if ($response->status() === 401) {
            $skew = self::clockSkew($response);
            if ($skew === null) {
                $this->pairing->forget();
            } else {
                $this->pairing->recordClockSkew($skew);
            }
        } elseif ($response->successful()) {
            $this->pairing->clearClockSkew();
        }

        return $response;
    }

    /**
     * What the owner is told when the Hub refused a signed call for the clock.
     */
    public static function clockMessage(int $skew): string
    {
        $by = CarbonInterval::seconds(abs($skew))->cascade()->forHumans(['parts' => 2]);

        return "PanelAlpha refused the request because this server's clock is {$by} "
            .($skew > 0 ? 'ahead' : 'behind')
            .'. The connection is kept: correct the server time (turn NTP on) and it works again.';
    }

    /**
     * Seconds this server's clock is ahead of the Hub's (negative: behind),
     * read from the `Date` of a Hub answer; null when the answer has none or
     * the two clocks are within the Hub's window. The Hub refuses a timestamp
     * more than five minutes off; a minute of that is left for the request's
     * own time and the header's one-second steps.
     */
    public static function clockSkew(Response $response): ?int
    {
        $date = $response->header('Date');
        $hubTime = $date !== '' ? strtotime($date) : false;
        if ($hubTime === false) {
            return null;
        }
        $skew = time() - $hubTime;

        return abs($skew) > self::CLOCK_TOLERANCE ? $skew : null;
    }

    /**
     * POST /api/panel/v1/upgrade-links (§11): the panel's install id, answered
     * with the Hub's order URL the browser is sent to. `return_url` is where
     * the order page's "Back to panel" link goes.
     */
    public function createUpgradeLink(string $appId, string $returnUrl): Response
    {
        return $this->unsigned('api/panel/v1/upgrade-links', [
            'app_id' => $appId,
            'product' => $this->panel->product(),
            'return_url' => $returnUrl,
        ]);
    }

    /**
     * The body with the panel's install id beside `product` (§2, §5a, §6), so
     * the Hub can pick the GO! plan by it from the licence server. Left out
     * entirely when the panel names none: a panel without
     * {@see HubInstallation}, or one that has no id.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function withAppId(array $body): array
    {
        $appId = $this->panel instanceof HubInstallation ? $this->panel->appId() : null;
        if ($appId !== null && $appId !== '') {
            $body['app_id'] = $appId;
        }

        return $body;
    }

    /**
     * Where the Hub sends a browser: the panel's address now, so the Hub
     * follows a panel that moved (a Settings URL, the Engine renaming its
     * domain); the origin stored at pairing time only when the panel names
     * none.
     */
    private function reportedAdminUrl(): string
    {
        $current = $this->panel->adminUrl();

        return $current !== '' ? $current : (string) $this->pairing->adminUrl();
    }

    /**
     * Signed POST /api/panel/v1/disconnect: the Hub removes its side of the
     * pairing (the caller forgets the panel's side).
     */
    public function disconnect(): Response
    {
        return $this->signed('api/panel/v1/disconnect', []);
    }

    /**
     * The fields a 422 names (`errors` keys such as `apps.3.id`), for the log:
     * the Hub refuses a report or a batch of events whole when one field
     * fails. Names only, never the messages or the values.
     *
     * @return list<string>
     */
    public static function refusedFields(Response $response): array
    {
        $errors = $response->json('errors');
        if (! is_array($errors)) {
            return [];
        }

        $fields = [];
        foreach (array_keys($errors) as $field) {
            if (is_string($field) && preg_match('/^[A-Za-z0-9_.*]{1,100}$/', $field) === 1) {
                $fields[] = $field;
            }
        }

        return array_slice($fields, 0, 20);
    }

    /**
     * Scheme, host and optional port of a URL, without path.
     */
    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (! isset($parts['scheme'], $parts['host']) || $parts['scheme'] === '' || $parts['host'] === '') {
            return rtrim($url, '/');
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * Whether a URL the Hub sent back is on the configured Hub origin. Anything
     * else (another host, another scheme, javascript:) is not followed or stored.
     */
    public static function isHubUrl(string $url): bool
    {
        $hub = parse_url(config()->string('hub.url'));
        $target = parse_url($url);
        if (! isset($hub['scheme'], $hub['host'], $target['scheme'], $target['host'])) {
            return false;
        }
        if (! in_array(strtolower($target['scheme']), ['http', 'https'], true)) {
            return false;
        }

        return self::originKey($hub) === self::originKey($target);
    }

    /**
     * @param  array<string, int|string>  $parts
     */
    private static function originKey(array $parts): string
    {
        $scheme = strtolower((string) $parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme.'://'.strtolower((string) $parts['host']).':'.$port;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function unsigned(string $path, array $body, int|float $timeout = self::TIMEOUT): Response
    {
        return Http::timeout($timeout)
            ->withoutRedirecting()
            ->acceptJson()
            ->asJson()
            ->post($this->url($path), $body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function signed(string $path, array $body): Response
    {
        $raw = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $canonical = implode("\n", ['POST', $path, $timestamp, hash('sha256', $raw)]);

        return Http::timeout(self::TIMEOUT)
            ->withoutRedirecting()
            ->acceptJson()
            ->withHeaders([
                'X-Server-Id' => (string) $this->pairing->serverId(),
                'X-Timestamp' => $timestamp,
                'X-Signature' => hash_hmac('sha256', $canonical, (string) $this->pairing->serverSecret()),
            ])
            ->withBody($raw, 'application/json')
            ->post($this->url($path));
    }

    private function url(string $path): string
    {
        return rtrim($this->pairing->hubUrl(), '/').'/'.$path;
    }
}
