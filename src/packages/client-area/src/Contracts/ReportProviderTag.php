<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * Whether a project's user switched the report provider's tracking tag off
 * (the payload's `report_provider_tag_disabled`). Only the paid product has a
 * report provider; Community answers false, the old column's default.
 */
interface ReportProviderTag
{
    public function disabled(Application $application): bool;
}
