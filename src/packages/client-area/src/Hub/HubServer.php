<?php

namespace PanelAlpha\ClientArea\Hub;

use PanelAlpha\EngineClient\Api\ServerApi;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Support\Payload;
use Throwable;

/**
 * The server a single-server panel runs on, as PanelAlpha Hub shows a
 * connected Engine (hub-connect-contract.md §6): `resource_usage`,
 * `engine_version` and `host`, read from the panel's own Engine, the same in
 * every product that reports. The Engine's answers are read once per
 * instance; an Engine that is down never stops the report.
 */
final class HubServer
{
    /** The Engine container's own host name, which its Docker daemon reports when it runs in it. */
    private const string ENGINE_CONTAINER_NAME = 'engine';

    /** The report's interval: `hub:report` runs every five minutes. */
    private const int INTERVAL_MINUTES = 5;

    /** Throughput in bytes per second, named as the Engine's `metrics/history` names it. */
    private const array RATES = ['net_in_bps', 'net_out_bps', 'disk_read_bps', 'disk_write_bps'];

    /** @var array<string, mixed>|null */
    private ?array $system = null;

    private ?EngineClient $engine = null;

    public function __construct(
        private readonly EngineResolver $engines,
    ) {}

    /**
     * The server's own name, never a container's: the Engine's `host.hostname`
     * when it is a full name, else the name the Engine holds a certificate for
     * (`cert_domain`, the server's name the panel itself starts on). The Engine
     * reads `host.hostname` from its Docker daemon, which names its own
     * container (`engine`) when it runs in one: a bare name is the last
     * resort, and that one never.
     */
    public function name(): ?string
    {
        $system = $this->system();
        $host = mb_substr(trim(Payload::string(Payload::object($system['host'] ?? null)['hostname'] ?? null)), 0, 255);
        if (str_contains($host, '.')) {
            return $host;
        }
        $certified = trim(Payload::string($system['cert_domain'] ?? null));
        if (str_contains($certified, '.') && filter_var($certified, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false) {
            return $certified;
        }

        return $host !== '' && $host !== self::ENGINE_CONTAINER_NAME ? $host : null;
    }

    /** The Engine's `default_ipv4`, or an empty string. */
    public function defaultIpv4(): string
    {
        return Payload::string($this->system()['default_ipv4'] ?? null);
    }

    /**
     * The server's usage as the Hub reads a connected Engine: the averages of
     * the last five minutes (the report's interval) from `metrics/history`,
     * the percentages from `metrics/current` where the history has none, and
     * the `system/info` host totals. Null when the Engine answers none of it.
     *
     * @return array{cpu_percent: float|null, ram_percent: float|null, disk_percent: float|null, cpu_cores: int|null, ram_total_bytes: int|null, disk_total_bytes: int|null, net_in_bps?: int|null, net_out_bps?: int|null, disk_read_bps?: int|null, disk_write_bps?: int|null}|null
     */
    public function resourceUsage(): ?array
    {
        $recent = $this->recentAverages();
        $current = null;
        $percent = function (string $metric, string $currentKey) use ($recent, &$current): ?float {
            if (isset($recent[$metric])) {
                return self::percent($recent[$metric]);
            }
            $current ??= $this->currentMetrics();

            return self::percent($current[$currentKey] ?? null);
        };
        $host = Payload::object($this->system()['host'] ?? null);

        $usage = [
            'cpu_percent' => $percent('cpu_percent', 'cpu_usage_percent'),
            'ram_percent' => $percent('ram_percent', 'ram_usage_percent'),
            'disk_percent' => $percent('disk_percent', 'disk_usage_percent'),
            'cpu_cores' => self::count($host['cpu_cores'] ?? null),
            'ram_total_bytes' => self::count($host['memory_total_bytes'] ?? null),
            'disk_total_bytes' => self::count($host['disk_total_bytes'] ?? null),
        ];
        // A negative rate is a counter that wrapped or reset: no rate, never a negative or a made-up 0.
        foreach (self::RATES as $rate) {
            $usage[$rate] = isset($recent[$rate]) && $recent[$rate] >= 0 ? (int) round($recent[$rate]) : null;
        }

        return array_filter($usage, fn ($v) => $v !== null) === [] ? null : $usage;
    }

    /**
     * The machine, from the Engine's `system/info` host facts; null when the
     * Engine names none.
     *
     * @return array{hostname: string|null, os: string|null, kernel: string|null, uptime_seconds: int|null, public_ipv4: string|null}|null
     */
    public function host(): ?array
    {
        $system = $this->system();
        $host = Payload::object($system['host'] ?? null);
        $ipv4 = Payload::string($host['ipv4'] ?? null);

        $facts = [
            'hostname' => $this->name(),
            'os' => self::text($host['os'] ?? null, 128),
            'kernel' => self::text($host['kernel'] ?? null, 128),
            'uptime_seconds' => is_numeric($host['uptime_seconds'] ?? null) && (int) $host['uptime_seconds'] >= 0 ? (int) $host['uptime_seconds'] : null,
            'public_ipv4' => filter_var($ipv4 !== '' ? $ipv4 : Payload::string($system['default_ipv4'] ?? null), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: null,
        ];

        return array_filter($facts, fn ($v) => $v !== null) === [] ? null : $facts;
    }

    public function engineVersion(): ?string
    {
        $version = trim(Payload::string($this->system()['version'] ?? null));

        // The Hub takes up to 64 characters; a longer one is not a version.
        return $version !== '' && strlen($version) <= 64 ? $version : null;
    }

    /**
     * The Engine's system info, read once.
     *
     * @return array<string, mixed>
     */
    private function system(): array
    {
        if ($this->system === null) {
            try {
                $this->system = (new SystemApi($this->engine()))->info();
            } catch (Throwable) {
                // The Engine being down must not stop the connect request or the report.
                $this->system = [];
            }
        }

        return $this->system;
    }

    /** A single-server panel has one Engine: the panel's own. */
    private function engine(): EngineClient
    {
        return $this->engine ??= $this->engines->forEngine($this->engines->defaultEngineId());
    }

    /**
     * Each metric's average over the last five one-minute buckets of
     * `metrics/history` (range 1h), the buckets without samples left out;
     * empty when the Engine answers none (an older Engine, a stopped collector).
     *
     * @return array<string, float>
     */
    private function recentAverages(): array
    {
        try {
            $buckets = array_slice((new ServerApi($this->engine()))->history('1h'), -self::INTERVAL_MINUTES);
        } catch (Throwable) {
            return [];
        }

        $averages = [];
        foreach (['cpu_percent', 'ram_percent', 'disk_percent', ...self::RATES] as $metric) {
            $sum = 0.0;
            $count = 0;
            foreach ($buckets as $bucket) {
                $value = is_numeric($bucket[$metric] ?? null) ? (float) $bucket[$metric] : null;
                if ($value !== null) {
                    $sum += $value;
                    $count++;
                }
            }
            if ($count > 0) {
                $averages[$metric] = $sum / (float) $count;
            }
        }

        return $averages;
    }

    /**
     * @return array<string, mixed>
     */
    private function currentMetrics(): array
    {
        try {
            return (new ServerApi($this->engine()))->metrics('current');
        } catch (Throwable) {
            return [];
        }
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = trim(Payload::string($value));

        return $value !== '' ? mb_substr($value, 0, $max) : null;
    }

    private static function percent(mixed $value): ?float
    {
        return is_numeric($value) ? round(max(0.0, min(100.0, (float) $value)), 1) : null;
    }

    private static function count(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
