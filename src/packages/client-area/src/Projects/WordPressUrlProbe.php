<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Hosting\HostGuard;
use PanelAlpha\ClientArea\Hosting\SslProbe;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * The address step of the WordPress import (`test-wordpress-url`, old
 * `testWordpressUrl` answer `{wordpress_detected, error_message}`): one
 * anonymous GET of the address, as a browser would open it. No login is sent,
 * so the old site counts no failed login; the Engine's connection test with
 * the wp-admin login stays the real check.
 *
 * - WordPress's own markers in the page (`/wp-content/`, `/wp-includes/`, the
 *   REST API `Link` header) → detected;
 * - a page without them → not detected (the Client Area's warning, which the
 *   user may continue past);
 * - a host the panel must not or cannot reach (HostGuard: unresolvable,
 *   private, the Engine's own address) or no answer → `error_message`,
 *   unless the Engine, which runs the import, takes the address: then not
 *   detected, and the connection test checks the site from the Engine.
 *
 * The connection is pinned to the guard's addresses (or the `ip_address` the
 * user gave for a named site whose DNS does not point there yet; an address in
 * the URL, in any spelling, is checked itself) and redirects are followed by
 * hand, each target checked again.
 */
final class WordPressUrlProbe
{
    public const string UNREACHABLE = 'The site cannot be reached at this address. Check the URL.';

    private const int MAX_REDIRECTS = 3;

    public function __construct(
        private readonly HostGuard $hosts,
        private readonly WordPressImportService $imports,
    ) {}

    /**
     * @param  HostingService|null  $service  the service the site is imported into, when known
     * @return array{wordpress_detected: bool, error_message: string|null}
     */
    public function test(string $url, ?string $ipAddress = null, ?HostingService $service = null): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $parts = parse_url($url);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = (string) ($parts['host'] ?? '');
            if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
                return self::unreachable();
            }
            $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

            $pinnedTo = $hop === 0 && self::isName($host) && $ipAddress !== null && $ipAddress !== '' ? $ipAddress : null;
            try {
                $addresses = $this->hosts->validatedAddresses($pinnedTo ?? $host);
            } catch (ValidationException $e) {
                $engineTakesIt = $this->imports->engineTakesSourceAddress($url, $pinnedTo, $service);

                return ['wordpress_detected' => false, 'error_message' => $engineTakesIt ? null : self::firstMessage($e)];
            }

            $response = self::fetch($url, $host, $port, $addresses[0]);
            if ($response === null) {
                return self::unreachable();
            }

            $location = $response->header('Location');
            if ($response->redirect() && $location !== '') {
                $url = self::absolute($url, $location);
                $ipAddress = null;

                continue;
            }

            return ['wordpress_detected' => self::isWordPress($response), 'error_message' => null];
        }

        return ['wordpress_detected' => false, 'error_message' => null];
    }

    private static function fetch(string $url, string $host, int $port, string $address): ?Response
    {
        try {
            return Http::withOptions([
                'allow_redirects' => false,
                'verify' => false,
                'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.SslProbe::endpoint($address)]],
            ])->timeout(5)->get($url);
        } catch (ConnectionException) {
            return null;
        }
    }

    /**
     * Whether the URL names its host; an address in the URL is where the
     * connection goes, so no other address may stand in for it. A host whose
     * last label is a number is an address in another spelling (`2130706433`,
     * `127.1`, `0x7f.1`), and curl decodes a `%` in a host.
     */
    private static function isName(string $host): bool
    {
        return preg_match('/^[a-z0-9_.-]+$/iD', $host) === 1
            && preg_match('/(?:^|\.)(?:0x[0-9a-f]*|[0-9]+)\.*$/iD', $host) !== 1;
    }

    private static function isWordPress(Response $response): bool
    {
        if (str_contains($response->header('Link'), 'api.w.org')) {
            return true;
        }
        $body = $response->body();

        return str_contains($body, '/wp-content/') || str_contains($body, '/wp-includes/');
    }

    /**
     * A redirect target, absolute or relative to the address it came from.
     */
    private static function absolute(string $from, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($from);
        if (str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https').':'.$location;
        }
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        return str_starts_with($location, '/') ? $origin.$location : $origin.'/'.$location;
    }

    private static function firstMessage(ValidationException $e): string
    {
        foreach ($e->errors() as $messages) {
            foreach ($messages as $message) {
                return $message;
            }
        }

        return self::UNREACHABLE;
    }

    /**
     * @return array{wordpress_detected: bool, error_message: string|null}
     */
    private static function unreachable(): array
    {
        return ['wordpress_detected' => false, 'error_message' => self::UNREACHABLE];
    }
}
