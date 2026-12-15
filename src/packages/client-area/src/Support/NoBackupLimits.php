<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\BackupLimits;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The controller's answer: no plan, so no backup limits and no disk quota
 * check.
 */
final class NoBackupLimits implements BackupLimits
{
    public function limitsFor(Application $application): array
    {
        return ['manual_max' => null, 'automatic_max' => null, 'size_max' => null, 'exclude_from_disk_quota' => true];
    }
}
