<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Which plan the panel runs as and what it offers: the one place a
 * plan-dependent yes/no is answered (table in
 * {@see \PanelAlpha\ClientArea\Access\PlanFeature}).
 *
 * Read at call time, so a licence change takes effect without a reinstall.
 * A plan's limits (project counts) are not features; that code reads
 * {@see self::plan()}.
 */
interface PlanFeatures
{
    public const string COMMUNITY = 'community';

    /**
     * `free` or one of the {@see LicenceType} constants.
     */
    public function plan(): string;

    /**
     * Whether the plan offers the feature (a
     * {@see \PanelAlpha\ClientArea\Access\PlanFeature} constant).
     */
    public function has(string $feature): bool;
}
