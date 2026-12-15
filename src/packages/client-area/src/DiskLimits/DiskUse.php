<?php

namespace PanelAlpha\ClientArea\DiskLimits;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * A project's disk use against its plan's disk limit, from the Engine's own
 * measurement the sync mirrors (`engine_payload.disk`, every 15 minutes on the
 * Engine): its files and its Docker data together, the figure the kernel
 * quota counts. `limitBytes` is null for no limit.
 *
 * Engine: core/app/Http/Resources/UserResource.php:89-103 (disk block), core/app/Lib/Host/ProjectDisk.php:97-111 (total_bytes = files_bytes + docker_bytes)
 */
final readonly class DiskUse
{
    public function __construct(
        public int $usageBytes,
        public ?int $limitBytes,
    ) {}

    /** Null when the Engine has not measured the project (yet): nothing is decided then. */
    public static function of(Application $application): ?self
    {
        $payload = $application->engine_payload;
        $disk = is_array($payload) && is_array($payload['disk'] ?? null) ? Payload::object($payload['disk']) : null;
        $usage = $disk === null ? null : Payload::int($disk['total_bytes'] ?? null);
        if ($usage === null) {
            return null;
        }
        $limit = Payload::int($disk['limit_bytes'] ?? null);

        // -1 (unlimited), 0 and a missing limit are no limit.
        return new self($usage, $limit !== null && $limit > 0 ? $limit : null);
    }

    public function over(): bool
    {
        return $this->limitBytes !== null && $this->usageBytes > $this->limitBytes;
    }
}
