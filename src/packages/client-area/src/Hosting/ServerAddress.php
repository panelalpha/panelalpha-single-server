<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * The IPv4 address that names the server of one project for SFTP and FTP.
 *
 * Order: the project mirror's own address ({@see Application::publicIp()}, no
 * Engine call), else the Engine's `system/info` of the project's own Engine,
 * read once per 300 s, else null (the caller falls back to the domain).
 *
 * The `system/info` answer follows the Engine's own project formula, the NAT
 * mapped `default_ipv4` when NAT mode is on and a row names it, else
 * `default_ipv4`:
 * Engine: core/app/Http/Controllers/SystemController.php:67 (`default_ipv4`), :71 (`ipv4_nat_mode`),
 * :72 (`ipv4_nat_maps`, rows `{local_ip, public_ip, …}`);
 * Engine: core/app/Lib/Project/ProjectIpAddresses.php:52-61 (`getIpAddresses`).
 *
 * No public-range check: a private address is shown as it is (the same as
 * `Application::publicIp()`). Only answers are cached, an "Engine answered but
 * has no usable IPv4" included; a failed read is reported and not cached.
 *
 * A server whose accounts sign in to SFTP elsewhere than at its own address
 * names that host and port in `system/info` (`sftp: {host, port}`);
 * {@see sftp()} reads it from the same cached answer.
 */
final class ServerAddress
{
    public const int TTL_SECONDS = 300;

    /** The SFTP port of an Engine, which it serves but does not report. */
    public const int ENGINE_SFTP_PORT = 2222;

    public function __construct(private readonly ServerTypes $serverTypes) {}

    public function ipv4(Application $application): ?string
    {
        $mirrored = $application->publicIp();
        if ($mirrored !== null) {
            return $mirrored;
        }

        return $this->serverInfo($application)['address'] ?? null;
    }

    /**
     * Where the project's SFTP accounts sign in: the host and port the server
     * reports, else its address ({@see ipv4()}, the domain without one) and
     * the Engine's port. An Engine reports none, so a project on one that is
     * mirrored with its own address makes no `system/info` call; a site on
     * another server (WP Cloud) has its own address too and still signs in
     * where its server says.
     *
     * @return array{host: string, port: int}
     */
    public function sftp(Application $application): array
    {
        $mirrored = $application->publicIp();
        $onEngine = $this->serverTypes->ofServer($application->engine_id) === ServerTypes::ENGINE;
        $info = $mirrored === null || ! $onEngine ? $this->serverInfo($application) : null;
        $reported = Payload::object($info['sftp'] ?? null);
        $host = Payload::string($reported['host'] ?? null);
        $port = Payload::int($reported['port'] ?? null);
        if ($host !== '' && $port !== null) {
            return ['host' => $host, 'port' => $port];
        }

        return ['host' => $mirrored ?? Payload::nullableString($info['address'] ?? null) ?? (string) $application->domain, 'port' => self::ENGINE_SFTP_PORT];
    }

    /**
     * What `system/info` of the project's Engine says of its addresses,
     * read once per {@see TTL_SECONDS}; null when it cannot be read.
     *
     * @return array{address: string|null, sftp: array{host: string, port: int}|null}|null
     */
    private function serverInfo(Application $application): ?array
    {
        // Resolving the Engine can fail too (an Engine id that is not configured),
        // so it sits inside the try with the read: every Engine failure gives the
        // domain and none is cached. `EngineValidationException` (a 422) is not an
        // `EngineException`; `EngineFeatures::answer()` catches both for this call.
        try {
            $engine = $application->engine();
            $connection = $engine->connection();
            $key = 'client-area:server-address:'.$connection->id.':'.md5($connection->url);

            $cached = Payload::object(Cache::get($key));
            if (array_key_exists('address', $cached)) {
                return ['address' => Payload::nullableString($cached['address']), 'sftp' => self::sftpOf($cached['sftp'] ?? null)];
            }

            $info = (new SystemApi($engine))->info();
        } catch (EngineException|EngineValidationException $e) {
            report($e);

            return null;
        }

        $answer = ['address' => $this->fromSystemInfo($info), 'sftp' => self::sftpOf($info['sftp'] ?? null)];
        Cache::put($key, $answer, self::TTL_SECONDS);

        return $answer;
    }

    /**
     * @return array{host: string, port: int}|null
     */
    private static function sftpOf(mixed $value): ?array
    {
        $sftp = Payload::object($value);
        $host = Payload::string($sftp['host'] ?? null);
        $port = Payload::int($sftp['port'] ?? null);

        return $host !== '' && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false && $port !== null && $port >= 1 && $port <= 65535
            ? ['host' => $host, 'port' => $port]
            : null;
    }

    /**
     * @param  array<string, mixed>  $info  the `data` of `GET system/info`
     */
    private function fromSystemInfo(array $info): ?string
    {
        $default = $this->ipv4Or($info['default_ipv4'] ?? null);
        if ($default === null) {
            return null;
        }

        if (Payload::bool($info['ipv4_nat_mode'] ?? null) === true) {
            foreach (Payload::objects($info['ipv4_nat_maps'] ?? []) as $row) {
                if (($row['local_ip'] ?? null) !== $default) {
                    continue;
                }

                $mapped = $this->ipv4Or($row['public_ip'] ?? null);
                if ($mapped !== null) {
                    return $mapped;
                }
            }
        }

        return $default;
    }

    private function ipv4Or(mixed $value): ?string
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? $value
            : null;
    }
}
