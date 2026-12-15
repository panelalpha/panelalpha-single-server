<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Support\Facades\Cache;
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
 */
final class ServerAddress
{
    public const int TTL_SECONDS = 300;

    public function ipv4(Application $application): ?string
    {
        $mirrored = $application->publicIp();
        if ($mirrored !== null) {
            return $mirrored;
        }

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
                return Payload::nullableString($cached['address']);
            }

            $info = (new SystemApi($engine))->info();
        } catch (EngineException|EngineValidationException $e) {
            report($e);

            return null;
        }

        $address = $this->fromSystemInfo($info);
        Cache::put($key, ['address' => $address], self::TTL_SECONDS);

        return $address;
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
