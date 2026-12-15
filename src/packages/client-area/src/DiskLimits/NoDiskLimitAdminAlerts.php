<?php

namespace PanelAlpha\ClientArea\DiskLimits;

use Carbon\CarbonInterface;
use PanelAlpha\ClientArea\Contracts\DiskLimitAdminAlerts;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Community: its one user is the admin and hears every step as the project's user.
 */
final class NoDiskLimitAdminAlerts implements DiskLimitAdminAlerts
{
    public function exceeded(Application $application, DiskUse $use, ?CarbonInterface $suspendAt): void {}

    public function suspended(Application $application, DiskUse $use): void {}

    public function cleared(Application $application, bool $unsuspended): void {}
}
