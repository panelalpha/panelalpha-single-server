<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Events\SslCertificateInstalled;
use PanelAlpha\ClientArea\Http\Presenters\SslCertificatePresenter;
use PanelAlpha\ClientArea\Jobs\Application\WatchSslOrderJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\ProvisionWaiter;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Throwable;

/**
 * The SSL certificates of one server account's domains: what the Engine holds,
 * what the domain really serves, orders, uploads and removals.
 */
final class SslCertificateService
{
    /**
     * How long one Engine `ssl-check` answer is reused: a check makes two TLS
     * handshakes and the Domains page reads it twice per domain. Installing or
     * requesting a certificate forgets it.
     */
    private const SSL_CHECK_TTL_SECONDS = 30;

    /**
     * The Engine runs only a few `ssl-check`s at once and answers one more
     * 429 with `Retry-After`; a domain add or a certificate install on the
     * same Engine takes those slots for a few seconds. The read waits once,
     * at most this long, and then shows the installed certificate instead.
     */
    private const int SSL_CHECK_BUSY_WAIT_SECONDS = 5;

    /** The wait when the Engine names none (before 2.5.1). */
    private const int SSL_CHECK_BUSY_DEFAULT_WAIT_SECONDS = 2;

    /**
     * The certificate order's Engine call may take this long (the HTTP-01
     * validation and the issuance), under nginx's 60 s for the `/api` request.
     */
    public const int SSL_ORDER_TIMEOUT_SECONDS = 50;

    /** The Engine's install-ssl-cert fields under the names the Client Area sends them. */
    private const array SSL_INSTALL_FIELDS = ['cert' => 'certificate', 'ca' => 'cabundle'];

    /** The look at the domain after an install the Engine did not answer in time: well inside the gateway's 60 s. */
    public const int SSL_INSTALL_LOOKUP_TIMEOUT_SECONDS = 10;

    /**
     * An Engine that predates the certificate removal route answers 405 (the
     * path serves a GET) or 404 (no such path); the panel says in plain words
     * that the server cannot do it rather than pass the framework's answer on.
     */
    public const SSL_REMOVE_UNAVAILABLE = 'This server\'s Engine cannot remove a certificate yet.';

    public function __construct(
        private readonly SslCertificatePresenter $certificates,
        private readonly ProjectDomains $projectDomains,
        private readonly ApplicationRepository $applications,
    ) {}

    /**
     * The SSL providers the CA can order from. The single-server Engine issues
     * Let's Encrypt itself, so this is a constant.
     *
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function sslOffer(): array
    {
        return [
            ['id' => 1, 'name' => "Let's Encrypt", 'slug' => 'lets-encrypt'],
        ];
    }

    /**
     * The installed certificate, or null when the Engine has none (404). A
     * domain that is not the project's answers the old key-0 422 `Invalid domain`.
     *
     * A domain added with SSL off has no certificate, while port 443 still
     * serves the host's fallback one, so it answers null without asking the Engine.
     *
     * @return array{data: array<string, mixed>|null}
     */
    public function installedSslCert(Application $application, string $domain, ?string $field = null): array
    {
        $match = $this->projectDomains->find($application, $domain);
        if ($match === null) {
            throw ValidationException::withMessages($field === null ? ['Invalid domain'] : [$field => ['Invalid domain']]);
        }
        if ((bool) (Payload::object($match['details'] ?? null)['ssl_disabled'] ?? false)) {
            return ['data' => null];
        }

        return ['data' => $this->serverCertificate($application, Payload::string($match['domain'] ?? ''))];
    }

    /**
     * The certificate a project domain really serves to visitors, from the
     * Engine's live `ssl-check`, with its verdict; null when nothing served
     * one. An Engine without the route falls back to the installed certificate.
     * `points_here` is also true for a domain served through a tunnel of its
     * own name ({@see withTunnelVerdict()}).
     *
     * @return array<string, mixed>|null
     */
    public function servedCertificate(Application $application, string $domain): ?array
    {
        $check = $this->sslCheck($application, $domain);

        return $check === null
            ? $this->engineCertificate($application, $domain)
            : $this->certificates->presentServed($check);
    }

    /**
     * The certificate visitors of one of the domain's aliases get: the
     * domain's own ({@see servedCertificate()}), judged for the alias.
     *
     * @return array<string, mixed>|null
     */
    public function servedToAlias(Application $application, string $domain, string $alias): ?array
    {
        $check = $this->sslCheck($application, $domain);

        return $check === null
            ? $this->engineCertificate($application, $domain)
            : $this->certificates->presentServedToAlias($check, $alias);
    }

    /**
     * The certificate the project's webserver really serves for the domain
     * (`ssl-check`'s `engine` side), in the installed route's shape; null
     * when it served none. The installed file stands in when the Engine has no
     * `ssl-check` or could not tell where the webserver listens.
     *
     * @return array<string, mixed>|null
     */
    public function serverCertificate(Application $application, string $domain): ?array
    {
        $check = $this->sslCheck($application, $domain);
        if ($check === null || ! is_array($check['engine'] ?? null)) {
            return $this->certificates->presentInstalled($this->readInstalledSslCert($application, $domain));
        }

        $served = $this->certificates->presentServed($check, 'engine');

        return $served === null ? null : ['id' => ''] + $served;
    }

    /**
     * The certificate the Engine holds for a project domain with its validity
     * verdict, in the installed route's shape without the empty `id`; null
     * when the Engine has none (or does not know the domain). The detected
     * routes read this instead of opening a TLS socket from the panel.
     *
     * @return array<string, mixed>|null
     */
    public function engineCertificate(Application $application, string $domain): ?array
    {
        $presented = $this->certificates->presentInstalled($this->readInstalledSslCert($application, $domain));

        return $presented === null ? null : array_diff_key($presented, ['id' => true]);
    }

    /**
     * Orders the certificate. An Engine that has not answered within
     * {@see SSL_ORDER_TIMEOUT_SECONDS} is still working on it: the order is
     * pending (`pending: true`, no error) and {@see WatchSslOrderJob} tells
     * the open pages once the certificate is there. An order that finished in
     * its call is announced only when the certificate is there, so an open
     * page does not clear a pending order.
     *
     * @return array{data: array<string, mixed>, pending?: true}
     */
    public function requestSslCert(Application $application, string $domain): array
    {
        $engineDomain = $this->engineDomain($application, $domain);
        try {
            $order = (new DomainsApi($application->engine()->withTimeout(self::SSL_ORDER_TIMEOUT_SECONDS)))->requestSslCert($application->engineProject(), $engineDomain);
        } catch (EngineUnavailableException $e) {
            if (! $e->answeredTooSlowly()) {
                throw $e;
            }
            $this->forgetSslCheck($application, $engineDomain);
            WatchSslOrderJob::dispatch($application->id, $engineDomain)->delay(now()->addSeconds(WatchSslOrderJob::POLL_SECONDS));

            return ['data' => [], 'pending' => true];
        }
        $this->forgetSslCheck($application, $engineDomain);

        if ($this->installedCertificateAfterOrder($application, $engineDomain)) {
            $this->broadcastSslInstalled($application);
        }

        return ['data' => $order];
    }

    /**
     * Whether the Engine would issue a certificate for the domain, asked before
     * an order so the SSL dialog can say why it will not. The Engine's
     * `request-ssl-cert` dry run answers without contacting the authority and
     * does not resolve DNS, so an eligible name can still fail the order. An
     * Engine that cannot answer leaves both null and the dialog orders as usual;
     * a name that is not the project's keeps the order's own 404.
     *
     * @return array{issuable: ?bool, reason: ?string}
     */
    public function sslEligibility(Application $application, string $domain): array
    {
        $engineDomain = $this->engineDomain($application, $domain);
        try {
            $plan = (new DomainsApi($application->engine()))->requestSslCert($application->engineProject(), $engineDomain, true);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 404) {
                throw $e;
            }

            return ['issuable' => null, 'reason' => null];
        } catch (EngineException) {
            return ['issuable' => null, 'reason' => null];
        }

        $reason = Payload::nullableString($plan['ineligible_reason'] ?? null);
        $reason = $reason === null || trim($reason) === '' ? null : EngineText::forClient(EngineText::friendly($reason) ?? $reason);
        $issuable = $plan['issuable'] ?? null;

        return [
            'issuable' => is_bool($issuable) ? $issuable : $reason === null,
            'reason' => $reason,
        ];
    }

    /**
     * Whether the Engine holds a certificate for the domain now; when it does
     * the open pages are told, as after an order that finished in its call.
     */
    public function announceInstalledCertificate(Application $application, string $engineDomain): bool
    {
        $this->forgetSslCheck($application, $engineDomain);
        if (! $this->installedCertificateAfterOrder($application, $engineDomain)) {
            return false;
        }
        $this->broadcastSslInstalled($application);

        return true;
    }

    /**
     * A project still being created (`pending`) refuses the upload as the
     * onboarding deploy does: the create would write the project's own
     * certificate over it. `shop.example.com.` is installed under the plain
     * name, the only form the reads and the delete know. The Engine installed
     * the certificate in this call, so every open page can show it at once.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException  keyed `domain` while the project is pending
     */
    public function installSslCert(Application $application, string $domain, array $params): void
    {
        if ($application->status === 'pending') {
            throw ValidationException::withMessages(['domain' => [ProvisionWaiter::STILL_CREATING]]);
        }
        $engineDomain = $this->engineDomain($application, rtrim($domain, '.'));
        $this->sendCertificate($application, $engineDomain, $params);
        $this->forgetSslCheck($application, $engineDomain);
        $this->broadcastSslInstalled($application);
    }

    /**
     * Removes the certificate installed on the project's domain and answers the
     * one the Engine gives it back (the certificate a new domain gets), in the
     * installed route's shape. The Engine's 404/405 there is the Engine that
     * predates the route, refused in the panel's own words.
     *
     * @return array{data: array<string, mixed>|null}
     */
    public function removeSslCert(Application $application, string $domain): array
    {
        $match = $this->projectDomains->find($application, $domain);
        if ($match === null) {
            throw ValidationException::withMessages(['Invalid domain']);
        }
        $engineDomain = Payload::string($match['domain'] ?? '');

        try {
            $certificate = (new DomainsApi($application->engine()))->removeSslCert($application->engineProject(), $engineDomain);
        } catch (EngineRequestException $e) {
            if (! in_array($e->engineStatus, [404, 405], true)) {
                throw $e;
            }

            throw ValidationException::withMessages(['domain' => self::SSL_REMOVE_UNAVAILABLE]);
        }

        $this->forgetSslCheck($application, $engineDomain);
        $this->broadcastSslInstalled($application);

        return ['data' => $this->certificates->presentInstalled($certificate)];
    }

    /**
     * The forced-HTTPS setting of one domain, shaped as the CA reads it. A
     * foreign domain is a 404, as in the old panel. `domain_shared_instances`
     * lists the account's other projects on the same domain; the CA filters out
     * the current one.
     *
     * @return array{data: array<string, mixed>}
     */
    public function sslSettings(Application $application, string $domain, Authenticatable $user): array
    {
        $match = $this->projectDomains->find($application, $domain);
        if ($match === null) {
            abort(404);
        }
        $domain = Payload::string($match['domain'] ?? '');
        $details = Payload::object($match['details'] ?? null);
        $certificate = $this->judgedCertificate($application, $domain);

        return ['data' => [
            'certificate_installed' => $certificate !== null,
            'certificate' => $certificate,
            'can_https_redirect' => $certificate !== null,
            'domain_shared_instances' => $this->sharedInstances($application, $domain, $user),
            'force_https_redirect' => (bool) ($details['force_https_redirect'] ?? false),
        ]];
    }

    /**
     * The full old `getSslInfo` certificate (unlike the installed route's six
     * keys), judged by what the webserver really serves rather than by the
     * file, which keeps the PEM and the names.
     *
     * @return array<string, mixed>|null
     */
    private function judgedCertificate(Application $application, string $domain): ?array
    {
        $certificate = $this->certificates->present($this->readInstalledSslCert($application, $domain));
        $check = $certificate === null ? null : $this->sslCheck($application, $domain);
        $served = $check === null ? null : $this->certificates->presentServed($check, 'engine');
        if ($certificate !== null && $served !== null) {
            $certificate = $this->certificates->judgedByServed($certificate, $served);
        }

        return $certificate;
    }

    /**
     * @return list<array{id: int, name: string, url: string}>
     */
    private function sharedInstances(Application $application, string $domain, Authenticatable $user): array
    {
        /** @var list<array{id: int, name: string, url: string}> $instances */
        $instances = $this->applications->forUser($user, false)
            ->filter(fn (Application $item): bool => (string) $item->domain === $domain)
            ->map(static fn (Application $item): array => [
                'id' => $item->id,
                'name' => (string) ($item->name ?? ''),
                'url' => $item->url(),
            ])
            ->values()
            ->all();

        return $instances;
    }

    /**
     * The Engine's `ssl-check` for a project domain, reused for
     * {@see SSL_CHECK_TTL_SECONDS}; null on an Engine without the route (404)
     * and while the Engine stays too busy to run it (429), which is not kept.
     *
     * @return array<string, mixed>|null
     */
    private function sslCheck(Application $application, string $domain): ?array
    {
        $key = self::sslCheckKey($application, $domain);
        /** @var mixed $cached */
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return Payload::object($cached);
        }

        try {
            $check = $this->askSslCheck($application, $domain);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404 && $e->engineStatus !== 429) {
                throw $e;
            }

            return null;
        }

        $check = $this->withTunnelVerdict($application, $domain, $check);

        Cache::put($key, $check, self::SSL_CHECK_TTL_SECONDS);

        return $check;
    }

    /**
     * The Engine's `ssl-check`, asked once more after its busy wait when it answers 429.
     *
     * @return array<string, mixed>
     */
    private function askSslCheck(Application $application, string $domain): array
    {
        $api = new DomainsApi($application->engine());
        try {
            return $api->sslCheck($application->engineProject(), $domain);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 429) {
                throw $e;
            }
            Sleep::sleep(self::sslCheckBusyWait($e));

            return $api->sslCheck($application->engineProject(), $domain);
        }
    }

    /**
     * The Engine sets `dns.points_here` only by comparing the domain's DNS
     * with the project's IPs, which a domain served through a tunnel never
     * matches. Such a domain counts as pointing here when one of its tunnels
     * has the domain's own name; a failed tunnel read keeps the Engine's verdict.
     *
     * @param  array<string, mixed>  $check  Engine `SslCheck` data
     * @return array<string, mixed>
     */
    private function withTunnelVerdict(Application $application, string $domain, array $check): array
    {
        $dns = Payload::object($check['dns'] ?? null);
        if (($dns['points_here'] ?? null) !== false) {
            return $check;
        }

        try {
            $tunnels = (new DomainsApi($application->engine()))->tunnels($application->engineProject(), $domain);
        } catch (EngineException $e) {
            if (! $e instanceof EngineRequestException || $e->engineStatus !== 404) {
                report($e);
            }

            return $check;
        }

        foreach ($tunnels as $tunnel) {
            $hostname = Payload::nullableString($tunnel['hostname'] ?? null);
            if ($hostname !== null && strtolower($hostname) === strtolower($domain)) {
                $check['dns'] = ['points_here' => true, 'tunnel' => Payload::nullableString($tunnel['provider'] ?? null)] + $dns;

                return $check;
            }
        }

        return $check;
    }

    /** The Engine's `Retry-After` in seconds, within 1 and {@see SSL_CHECK_BUSY_WAIT_SECONDS}. */
    private static function sslCheckBusyWait(EngineRequestException $e): int
    {
        $header = trim((string) $e->response?->header('Retry-After'));
        $seconds = ctype_digit($header) ? (int) $header : self::SSL_CHECK_BUSY_DEFAULT_WAIT_SECONDS;

        return max(1, min(self::SSL_CHECK_BUSY_WAIT_SECONDS, $seconds));
    }

    public function forgetSslCheck(Application $application, string $domain): void
    {
        Cache::forget(self::sslCheckKey($application, $domain));
    }

    /**
     * `shop.example.com.` is the same name: an install under it must forget
     * the check read under the plain one.
     */
    private static function sslCheckKey(Application $application, string $domain): string
    {
        return 'client-area.ssl-check:'.$application->engine_id.':'.$application->engineProject()->username.':'.rtrim(strtolower($domain), '.');
    }

    /**
     * The Engine's installed certificate for the domain, or null on a 404.
     *
     * @return array<string, mixed>|null
     */
    private function readInstalledSslCert(Application $application, string $domain): ?array
    {
        try {
            return (new DomainsApi($application->engine()))->installedSslCert($application->engineProject(), $domain);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * The Engine name for a domain the CA sent to a route that does not list
     * the project's domains: only the presented main domain
     * costs one `GET domains`, where a domain of exactly that name still wins.
     */
    private function engineDomain(Application $application, string $domain): string
    {
        if ($application->engineDomainName($domain) === $domain) {
            return $domain;
        }

        $match = $this->projectDomains->find($application, $domain);

        return $match === null ? $domain : Payload::string($match['domain'] ?? '');
    }

    /**
     * Installs the certificate. The Engine may take the install and not answer
     * in time (installs of one project wait for each other there): a domain
     * that carries the sent certificate now was installed, anything else keeps
     * the 503. The Engine's refusal names its own fields (`cert`, `ca`) and
     * comes back under the ones the dialog sent (`certificate`, `cabundle`).
     *
     * @param  array<string, mixed>  $params
     */
    private function sendCertificate(Application $application, string $engineDomain, array $params): void
    {
        $certificate = Payload::string($params['certificate'] ?? '');
        try {
            (new DomainsApi($application->engine()))->installSslCert($application->engineProject(), $engineDomain, [
                'cert' => $certificate,
                'key' => Payload::string($params['key'] ?? ''),
                'ca' => Payload::string($params['cabundle'] ?? ''),
            ]);
        } catch (EngineUnavailableException $e) {
            if (! $e->answeredTooSlowly() || ! $this->installedMeanwhile($application, $engineDomain, $certificate)) {
                throw $e;
            }
        } catch (EngineValidationException $e) {
            throw $e->withFieldsRenamed(static fn (string $field): string => self::SSL_INSTALL_FIELDS[$field] ?? $field);
        }
    }

    /**
     * Whether the domain carries `$certificate` now: the same certificate by
     * its SHA-256 fingerprint (the same PEM text where one does not parse).
     * False when the look fails too. Engine:
     * core/app/Http/Controllers/User/DomainController.php -> DomainController::installedSslCert
     */
    private function installedMeanwhile(Application $application, string $engineDomain, string $certificate): bool
    {
        try {
            $installed = (new DomainsApi($application->engine()->withTimeout(self::SSL_INSTALL_LOOKUP_TIMEOUT_SECONDS)))
                ->installedSslCert($application->engineProject(), $engineDomain);
        } catch (EngineException) {
            return false;
        }

        return self::sameCertificate(Payload::nullableString($installed['certificate'] ?? null) ?? '', $certificate);
    }

    private static function sameCertificate(string $installed, string $sent): bool
    {
        if (trim($installed) === '' || trim($sent) === '') {
            return false;
        }
        $fingerprint = static fn (string $pem): ?string => ($print = @openssl_x509_fingerprint($pem, 'sha256')) === false ? null : $print;
        $a = $fingerprint($installed);
        $b = $fingerprint($sent);
        if ($a !== null && $b !== null) {
            return hash_equals($a, $b);
        }

        return preg_replace('/\s+/', '', $installed) === preg_replace('/\s+/', '', $sent);
    }

    /**
     * Tells the project's open pages that a certificate changed. A push that
     * cannot be delivered is reported, never turned into a failed SSL write.
     */
    private function broadcastSslInstalled(Application $application): void
    {
        try {
            SslCertificateInstalled::forEveryone($application);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function installedCertificateAfterOrder(Application $application, string $domain): bool
    {
        try {
            return $this->readInstalledSslCert($application, $domain) !== null;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
