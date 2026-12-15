<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * The UTC cron a project without a backup schedule starts from, so the
 * automatic-backup dialog does not offer midnight. Without a default the
 * dialog keeps midnight.
 */
interface DefaultBackupSchedule
{
    /**
     * The Engine cron (`minute hour day-of-month month day-of-week`, UTC) a
     * project without a schedule starts from, or null when the panel has no
     * default.
     */
    public function cronFor(Application $application): ?string;
}
