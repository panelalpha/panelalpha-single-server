<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * A project's backup limits (old `AbstractBackups::resolveLimits()`). Community
 * has no plans and no limits; the paid Admin Area binds the matched backup
 * container's limits, else the plan's.
 */
interface BackupLimits
{
    /**
     * `manual_max` / `automatic_max`: a number of backups, `size_max`: GB; null
     * is unlimited. `exclude_from_disk_quota` false makes a backup need room in
     * the project's disk quota.
     *
     * @return array{manual_max: int|null, automatic_max: int|null, size_max: int|null, exclude_from_disk_quota: bool}
     */
    public function limitsFor(Application $application): array;
}
