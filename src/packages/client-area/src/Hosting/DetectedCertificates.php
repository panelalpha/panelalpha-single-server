<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The last certificate a project's domain was found to serve
 * (`ssl/certificate/detected`), kept so the project payload can carry it with
 * the time it was checked. The Client Area asks again only once that time is
 * older than its own cache window, not once per row on every project list
 * view.
 */
final class DetectedCertificates
{
    /** The Client Area's longest window (2880 minutes) for a detected certificate. */
    private const int TTL_SECONDS = 172800;

    /**
     * @param  array<string, mixed>|null  $certificate
     */
    public static function remember(Application $application, string $domain, ?array $certificate): void
    {
        Cache::put(self::key($application->id, $domain), [
            'certificate' => $certificate,
            'checked_at' => now()->getTimestamp(),
        ], self::TTL_SECONDS);
    }

    /**
     * The `domain_ssl_details` keys of the detected certificate: both null when
     * the domain was not checked yet.
     *
     * @return array{detected_ssl_cert: array<string, mixed>|null, detected_ssl_cert_checked_time: int|null}
     */
    public static function details(Application $application, string $domain): array
    {
        $cached = $domain === '' ? null : Cache::get(self::key($application->id, $domain));
        if (! is_array($cached) || ! is_int($cached['checked_at'] ?? null)) {
            return ['detected_ssl_cert' => null, 'detected_ssl_cert_checked_time' => null];
        }

        return [
            'detected_ssl_cert' => is_array($cached['certificate'] ?? null) ? Payload::object($cached['certificate']) : null,
            'detected_ssl_cert_checked_time' => $cached['checked_at'],
        ];
    }

    private static function key(int $applicationId, string $domain): string
    {
        return 'client-area:detected-ssl-cert:'.$applicationId.':'.sha1(strtolower($domain));
    }
}
