<?php

namespace PanelAlpha\ClientArea\Settings;

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\SelfProject;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * Moves the panel to a new URL: the URL's host becomes the main domain of the
 * panel's own Engine project, answering HTTPS on the URL's port only, and the address the panel leaves is deleted,
 * so its name and port are free for another project.
 *
 * In the Engine's order, the old address answering until the last step: a new host is added as an addon domain
 * and gets its certificate (the server's own name keeps the Engine's); one `PUT` makes it the main domain on its
 * port, which redeploys the panel so APP_URL follows; then the old main domain, an addon by then, is deleted. The same host on another port is one `PUT` on
 * the main domain. Domains added by hand stay; the addon an older panel added for its URL goes too, and
 * so does the one a refused or failed move added itself.
 *
 * A host that already carries a trusted certificate (a name the panel answered on before and kept) is not ordered
 * another one. When the authority only refuses for now (its rate limit: a name moved back and forth, a test box
 * reinstalled), the move still goes through: the new host serves the Engine's certificate until one is issued, the
 * old main domain stays as an addon with its own certificate, so the panel keeps answering there, and
 * {@see self::finishPending()} (scheduled) asks again and removes the old name once the new one has its certificate.
 * Any other refusal (the name does not point here, a zone no authority issues under) still stops the move.
 */
final class PanelAddressMove
{
    public const string NOT_CONFIGURED = 'The domain cannot be changed because the panel cannot find its own Engine project.';

    public const string SSL_FAILED = 'The SSL certificate could not be issued. Point the domain\'s DNS at this server and try again.';

    public const string ENGINE_FAILED = 'The Engine could not register the domain. Try again later.';

    public const string ENGINE_TOO_OLD = 'This Engine cannot move the panel to another address. Update the Engine, then try again.';

    public const string BUSY = 'The panel is being deployed or backed up. Save again once that has finished.';

    /**
     * `%s` is the panel's project. A panel installed as the README says has the permission; one installed before
     * gets it once on the server, as the Engine has no API for it.
     */
    public const string PORTS_NOT_ALLOWED = 'This server lets the panel answer on port 443 only: another port opens it in the server\'s firewall, which only the server\'s operator can allow. Keep 443, or allow it once on the server with `pae system:public-routing:allow %s --ports`.';

    /** `%1$s` is the host, `%2$s` the panel's project. */
    public const string HOST_NOT_ALLOWED = '%1$s is the server\'s own name, which only the server\'s operator can give to an app. Allow it once on the server with `pae system:public-routing:allow %2$s --host-domain`.';

    /** `%1$s` the new host, `%2$s` the authority's refusal, `%3$s` the name that keeps answering. */
    public const string CERTIFICATE_PENDING = 'The panel answers on %1$s now, but its certificate could not be issued yet: %2$s Until it is, browsers warn on %1$s; %3$s keeps answering with its own certificate. The panel asks for the certificate again every 15 minutes.';

    /** `%s` is the address. */
    public const string NOT_THIS_SERVER = '%s is not an address of this server.';

    /** The setting that holds the move waiting for its certificate: `{"host": …, "previous": …}`. */
    public const string PENDING = 'panel_address.pending_certificate';

    private const int DEFAULT_PORT = 443;

    /** The Engine release whose domain update takes `main` and `https_ports`, also on a project without a main domain. */
    private const string MAIN_SWITCH_SINCE = '2.3.0';

    /** The certificate status the Engine gives a certificate browsers accept (`CertificateStatus::TRUSTED`). */
    private const string TRUSTED = 'trusted';

    private ?string $warning = null;

    public function __construct(
        private readonly EngineResolver $engines,
        private readonly PanelUrl $panelUrl,
        private readonly PanelSettings $settings,
    ) {}

    /**
     * What the last {@see move()} could not finish yet: the certificate the new host waits for, or null.
     */
    public function warning(): ?string
    {
        return $this->warning;
    }

    /**
     * @return bool whether the panel's address changed: the old one no longer answers
     *
     * @throws ValidationException  422 on `url`: the Engine refused the domain, the port or the certificate
     */
    public function move(string $host, int $port): bool
    {
        $self = $this->selfProject();
        if ($self === null) {
            abort(409, self::NOT_CONFIGURED);
        }
        [$engineId, $project, $api] = $self;

        $domains = $this->engineCall(static fn (): array => $api->domains($project));
        $main = self::find($domains, static fn (array $domain): bool => ($domain['type'] ?? null) === 'main');
        $mainName = $main === null ? null : strtolower(Payload::string($main['domain'] ?? null));

        $this->warning = null;
        $pending = null;
        if (self::servedWithoutDomain($main, $host, $port)) {
            $this->assertServerAddress($engineId, $host);
            $moved = false;
        } elseif ($host === $mainName) {
            $moved = $this->movePort($engineId, $api, $project, $main, $host, $port);
        } else {
            $pending = $this->moveHost($engineId, $api, $project, $domains, $main, $host, $port);
            $moved = true;
        }

        $this->dropPrevious($api, $project, $domains, $host, $mainName);
        $this->settlePending($api, $project, $host, $pending === null ? null : (string) $mainName);

        return $moved;
    }

    /**
     * The main domain answers HTTPS on another port.
     *
     * @param  ?array<string, mixed>  $main
     * @return bool whether the port changed
     */
    private function movePort(int $engineId, DomainsApi $api, EngineProject $project, ?array $main, string $host, int $port): bool
    {
        if (self::mainPort($main) === $port) {
            return false;
        }
        $this->assertMovable($engineId, $main);
        $this->update($api, $project, $host, ['https_ports' => [$port], 'https_port' => $port]);

        return true;
    }

    /**
     * Another host becomes the main domain and the old main domain goes, unless it keeps answering while the new
     * host waits for its certificate.
     *
     * @param  list<array<string, mixed>>  $domains
     * @param  ?array<string, mixed>  $main
     * @return ?string the authority's refusal the new host waits out, or null when it has its certificate
     */
    private function moveHost(int $engineId, DomainsApi $api, EngineProject $project, array $domains, ?array $main, string $host, int $port): ?string
    {
        $this->assertMovable($engineId, $main);
        $mainName = $main === null ? '' : strtolower(Payload::string($main['domain'] ?? null));
        $target = self::find($domains, static fn (array $domain): bool => strtolower(Payload::string($domain['domain'] ?? null)) === $host);

        $pending = $this->makeMain($engineId, $api, $project, $target, $host, $port, keepsOldName: $mainName !== '');
        if ($mainName !== '') {
            $this->leaveOldMain($api, $project, $mainName, $host, $pending);
        }

        return $pending;
    }

    /**
     * The host added when it is not a domain yet, given its certificate and made the main domain on the port. A host
     * this attempt added goes again when the attempt fails.
     *
     * @param  ?array<string, mixed>  $target  the host's domain when the project has it already
     */
    private function makeMain(int $engineId, DomainsApi $api, EngineProject $project, ?array $target, string $host, int $port, bool $keepsOldName): ?string
    {
        $added = $target === null;
        if ($added) {
            $this->create($api, $project, $host);
        }

        try {
            $pending = $this->needsCertificate($engineId, $api, $project, $host, $added)
                ? $this->requestSsl($api, $project, $host, deferRateLimit: $keepsOldName)
                : null;

            $change = ['main' => true];
            if (self::ports($target) !== [$port]) {
                $change += ['https_ports' => [$port], 'https_port' => $port];
            }
            $this->update($api, $project, $host, $change);
        } catch (\Throwable $e) {
            if ($added) {
                $this->withdraw($api, $project, $host);
            }

            throw $e;
        }

        return $pending;
    }

    /**
     * The server's own name is served with the certificate the Engine holds for it; the Engine refuses to request
     * another under its shared zone. A name that kept a trusted certificate needs none.
     */
    private function needsCertificate(int $engineId, DomainsApi $api, EngineProject $project, string $host, bool $added): bool
    {
        return $host !== $this->serverName($engineId) && ($added || ! $this->hasTrustedCertificate($api, $project, $host));
    }

    /**
     * The old main domain is deleted once the new host has its certificate; until then it keeps answering.
     */
    private function leaveOldMain(DomainsApi $api, EngineProject $project, string $mainName, string $host, ?string $pending): void
    {
        if ($pending === null) {
            $this->delete($api, $project, $mainName);

            return;
        }
        $this->warning = sprintf(self::CERTIFICATE_PENDING, $host, $pending, $mainName);
        Log::warning('The panel moved before its certificate could be issued.', ['domain' => $host, 'error' => $pending]);
    }

    /**
     * The scheduled second half of a move whose certificate the authority refused for now: once the new host has a
     * trusted certificate, the old name that kept answering goes. Nothing happens without such a move, while the
     * authority still refuses, or when the Engine cannot be asked; a panel moved elsewhere since forgets it.
     */
    public function finishPending(): void
    {
        $pending = $this->pending();
        $self = $this->selfProject();
        if ($pending === null || $self === null) {
            return;
        }
        [, $project, $api] = $self;

        try {
            $domains = $api->domains($project);
        } catch (EngineException|EngineValidationException) {
            return;
        }
        $main = self::find($domains, static fn (array $domain): bool => ($domain['type'] ?? null) === 'main');
        if ($main === null || strtolower(Payload::string($main['domain'] ?? null)) !== $pending['host']) {
            $this->settings->forget(self::PENDING);

            return;
        }

        if (! $this->hasTrustedCertificate($api, $project, $pending['host'])) {
            try {
                $api->requestSslCert($project, $pending['host']);
            } catch (EngineException|EngineValidationException $e) {
                Log::info('The panel\'s certificate is still not issued.', ['domain' => $pending['host'], 'error' => $e->getMessage()]);

                return;
            }
        }

        $previous = self::find($domains, static fn (array $domain): bool => strtolower(Payload::string($domain['domain'] ?? null)) === $pending['previous']
            && ($domain['type'] ?? null) !== 'main');
        if ($previous !== null) {
            $this->delete($api, $project, $pending['previous']);
        }
        $this->settings->forget(self::PENDING);
    }

    /**
     * The panel's own project on the panel's own Engine, or null when the panel does not know it.
     *
     * @return ?array{0: int, 1: EngineProject, 2: DomainsApi}
     */
    private function selfProject(): ?array
    {
        $username = SelfProject::username();
        if ($username === null) {
            return null;
        }
        $engineId = $this->engines->defaultEngineId();

        return [$engineId, new EngineProject($engineId, $username), new DomainsApi($this->engines->forEngine($engineId))];
    }

    /**
     * After a move: a move that waits for its certificate is recorded; one recorded before is settled by this one,
     * its kept name going unless it is the panel's address again.
     */
    private function settlePending(DomainsApi $api, EngineProject $project, string $host, ?string $keptName): void
    {
        $before = $this->pending();
        if ($before !== null && $keptName === null && $before['host'] === $host) {
            // Only the port changed: the move still waits for its certificate.
            return;
        }
        if ($before !== null && $before['previous'] !== $host && $before['previous'] !== $keptName) {
            $this->delete($api, $project, $before['previous']);
        }

        if ($keptName !== null) {
            $this->settings->set(self::PENDING, (string) json_encode(['host' => $host, 'previous' => $keptName]));
        } elseif ($before !== null) {
            $this->settings->forget(self::PENDING);
        }
    }

    /**
     * @return ?array{host: string, previous: string}
     */
    private function pending(): ?array
    {
        $stored = json_decode((string) $this->settings->get(self::PENDING), true);
        if (! is_array($stored)) {
            return null;
        }
        $host = strtolower(Payload::string($stored['host'] ?? null));
        $previous = strtolower(Payload::string($stored['previous'] ?? null));

        return $host === '' || $previous === '' ? null : ['host' => $host, 'previous' => $previous];
    }

    /**
     * Whether the Engine already serves the host a certificate browsers accept; false when it cannot say.
     */
    private function hasTrustedCertificate(DomainsApi $api, EngineProject $project, string $host): bool
    {
        try {
            return Payload::string($api->installedSslCert($project, $host)['status'] ?? null) === self::TRUSTED;
        } catch (EngineException|EngineValidationException) {
            return false;
        }
    }

    /**
     * A panel installed on an address has no domain: the Engine's catch-all serves the server's addresses on 443,
     * so such an address is the panel's already.
     *
     * @param  ?array<string, mixed>  $main
     */
    private static function servedWithoutDomain(?array $main, string $host, int $port): bool
    {
        return $main === null && $port === self::DEFAULT_PORT && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false;
    }

    /**
     * The Engine's catch-all serves the server's own addresses only; any other address would become the panel's URL
     * while the panel never answers there.
     *
     * @throws ValidationException  422 on `url`
     */
    private function assertServerAddress(int $engineId, string $host): void
    {
        $info = $this->engineCall(fn (): array => (new SystemApi($this->engines->forEngine($engineId)))->info());
        $known = [...ServerAddresses::fromSystemInfo($info), (string) parse_url($this->panelUrl->base(), PHP_URL_HOST)];
        if (! ServerAddresses::contains($known, $host)) {
            throw ValidationException::withMessages(['url' => [sprintf(self::NOT_THIS_SERVER, $host)]]);
        }
    }

    /**
     * An older Engine reports no HTTPS ports, ignores `main` and cannot move the main domain off 443. A project
     * without a main domain has none to read that from, so the Engine's release decides.
     *
     * @param  ?array<string, mixed>  $main
     */
    private function assertMovable(int $engineId, ?array $main): void
    {
        $movable = $main === null
            ? EngineFeatures::versionAtLeast($this->engines->forEngine($engineId), self::MAIN_SWITCH_SINCE)
            : array_key_exists('https_ports', Payload::object($main['details'] ?? null));
        if (! $movable) {
            throw ValidationException::withMessages(['url' => [self::ENGINE_TOO_OLD]]);
        }
    }

    private function create(DomainsApi $api, EngineProject $project, string $host): void
    {
        try {
            $api->createDomain($project, ['domain' => $host, 'type' => 'addon']);
        } catch (EngineValidationException $e) {
            // The Engine's own refusal (a domain that exists, a limit, the server's name) is the answer to the owner.
            throw ValidationException::withMessages(['url' => [$this->refusal($e, $project, $host)]]);
        } catch (EngineException) {
            abort(502, self::ENGINE_FAILED);
        }
    }

    /**
     * The Engine's refusal names its reason ("Could not obtain a certificate for x: DNS problem …"), so it is the
     * answer, read through `EngineErrors::message()`; a known refusal such as a name under a shared zone reads as the
     * panel's friendly sentence there. `SSL_FAILED` only when it says nothing.
     */
    private function requestSsl(DomainsApi $api, EngineProject $project, string $host, bool $deferRateLimit = false): ?string
    {
        try {
            $api->requestSslCert($project, $host);

            return null;
        } catch (EngineValidationException $e) {
            $message = trim(EngineErrors::message($e));
            if ($deferRateLimit && self::isRateLimited($e->getMessage().' '.$message)) {
                return $message;
            }
            throw ValidationException::withMessages(['url' => [$message !== '' ? $message : self::SSL_FAILED]]);
        } catch (EngineException) {
            abort(502, self::ENGINE_FAILED);
        }
    }

    /**
     * The authority refuses for now, not for the name: its rate limits ("too many certificates (5) already issued
     * for this exact set of identifiers …", "rateLimited"). The Engine passes the authority's text on (422).
     */
    private static function isRateLimited(string $message): bool
    {
        return preg_match('/too many (certificates|new orders|failed authorizations)|rate ?limit/i', $message) === 1;
    }

    /**
     * The Engine's own name (`system/info` `cert_domain`), or null when it has none or cannot say.
     */
    private function serverName(int $engineId): ?string
    {
        try {
            $name = strtolower(trim(Payload::string((new SystemApi($this->engines->forEngine($engineId)))->info()['cert_domain'] ?? null), " \t\n\r\0\x0B."));
        } catch (EngineException|EngineValidationException) {
            return null;
        }

        return $name === '' ? null : $name;
    }

    /**
     * @param  array{main?: true, https_ports?: list<int>, https_port?: int}  $change
     */
    private function update(DomainsApi $api, EngineProject $project, string $host, array $change): void
    {
        try {
            $api->updateDomain($project, $host, $change);
        } catch (EngineValidationException $e) {
            throw ValidationException::withMessages(['url' => [$this->refusal($e, $project, $host)]]);
        } catch (EngineRequestException $e) {
            abort($e->engineStatus === 409 ? 409 : 502, $e->engineStatus === 409 ? self::BUSY : self::ENGINE_FAILED);
        } catch (EngineException) {
            abort(502, self::ENGINE_FAILED);
        }
    }

    /**
     * After the move the panel answers on its new address, so a domain left behind is logged, not an error: it
     * only keeps answering until it is deleted by hand.
     */
    private function delete(DomainsApi $api, EngineProject $project, string $name): void
    {
        try {
            $api->deleteDomain($project, $name);
        } catch (EngineException|EngineValidationException $e) {
            Log::warning('A domain of the panel\'s project could not be deleted.', [
                'domain' => $name,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The domain this attempt added goes again when the attempt fails, so a refused move leaves the project's
     * domains as they were. It stays when the Engine made it the main domain before it failed, and when the Engine
     * cannot say what it did: deleting the project's main domain would leave the panel without an address.
     */
    private function withdraw(DomainsApi $api, EngineProject $project, string $host): void
    {
        try {
            $domains = $api->domains($project);
        } catch (EngineException|EngineValidationException $e) {
            Log::warning('A domain added by a failed move could not be removed.', [
                'domain' => $host,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $added = self::find($domains, static fn (array $domain): bool => strtolower(Payload::string($domain['domain'] ?? null)) === $host);
        if ($added !== null && ($added['type'] ?? null) !== 'main') {
            $this->delete($api, $project, $host);
        }
    }

    /**
     * The two refusals only the server's operator can lift name the command that lifts them.
     */
    private function refusal(EngineValidationException $e, EngineProject $project, string $host): string
    {
        return match (true) {
            $e->hasProblem('https_port_not_allowed') => sprintf(self::PORTS_NOT_ALLOWED, $project->username),
            $e->hasProblem('host_domain_not_allowed') => sprintf(self::HOST_NOT_ALLOWED, $host, $project->username),
            default => EngineErrors::message($e),
        };
    }

    /**
     * Only the addon of the previous panel URL, as an older panel added it: the main domain and anything
     * added by hand stay.
     *
     * @param  list<array<string, mixed>>  $domains
     */
    private function dropPrevious(DomainsApi $api, EngineProject $project, array $domains, string $host, ?string $mainName): void
    {
        $stored = $this->panelUrl->stored();
        $previous = $stored === null ? null : parse_url($stored, PHP_URL_HOST);
        if (! is_string($previous) || $previous === '') {
            return;
        }
        $previous = strtolower($previous);
        if ($previous === $host || $previous === $mainName) {
            return;
        }

        $addon = self::find($domains, static fn (array $domain): bool => strtolower(Payload::string($domain['domain'] ?? null)) === $previous
            && ($domain['type'] ?? null) === 'addon');
        if ($addon !== null) {
            $this->delete($api, $project, Payload::string($addon['domain']));
        }
    }

    /**
     * The ports a domain answers HTTPS on; 443 for one the Engine reports none for (a new one, an older
     * Engine).
     *
     * @param  ?array<string, mixed>  $domain
     * @return list<int>
     */
    private static function ports(?array $domain): array
    {
        $ports = Payload::ints(Payload::object($domain['details'] ?? null)['https_ports'] ?? null);

        return $ports === [] ? [self::DEFAULT_PORT] : $ports;
    }

    /**
     * @param  ?array<string, mixed>  $domain
     */
    private static function mainPort(?array $domain): int
    {
        return Payload::int(Payload::object($domain['details'] ?? null)['https_port'] ?? null) ?? self::DEFAULT_PORT;
    }

    /**
     * @param  list<array<string, mixed>>  $domains
     * @param  callable(array<string, mixed>): bool  $match
     * @return ?array<string, mixed>
     */
    private static function find(array $domains, callable $match): ?array
    {
        foreach ($domains as $domain) {
            if ($match($domain)) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function engineCall(callable $call): mixed
    {
        try {
            return $call();
        } catch (EngineException|EngineValidationException) {
            abort(502, self::ENGINE_FAILED);
        }
    }
}
