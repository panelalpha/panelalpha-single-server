<?php

namespace PanelAlpha\ClientArea\Contracts;

use Carbon\CarbonInterface;
use PanelAlpha\ClientArea\DiskLimits\DiskUse;
use PanelAlpha\ClientArea\Models\Application;

/**
 * What the admins hear of a project's disk-limit episode, once per step
 * ({@see \PanelAlpha\ClientArea\DiskLimits\DiskLimitEnforcer}). Community has no
 * admins apart from its one user, who hears it as the project's user; a paid
 * edition binds its admin notifications.
 */
interface DiskLimitAdminAlerts
{
    /** The project went over its limit; it is suspended at `$suspendAt` unless back under (null: warn only). */
    public function exceeded(Application $application, DiskUse $use, ?CarbonInterface $suspendAt): void;

    /** The grace period ended with the project still over: the panel suspended it. */
    public function suspended(Application $application, DiskUse $use): void;

    /** The project is back under its limit; `$unsuspended` when the panel lifted its own suspension. */
    public function cleared(Application $application, bool $unsuspended): void;
}
