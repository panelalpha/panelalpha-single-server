<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\ReportProviderTag;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Community's {@see ReportProviderTag}: there is no report provider tag to
 * switch off.
 */
final class NoReportProviderTag implements ReportProviderTag
{
    public function disabled(Application $application): bool
    {
        return false;
    }
}
