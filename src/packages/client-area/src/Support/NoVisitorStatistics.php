<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\VisitorStatistics;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Community's answer: no report provider, so the Engine's AWStats answers
 * every report.
 */
final class NoVisitorStatistics implements VisitorStatistics
{
    public function visitors(Application $application, string $period): ?array
    {
        return null;
    }

    public function breakdown(Application $application, string $type, string $period): ?array
    {
        return null;
    }

    public function summary(Application $application): ?array
    {
        return null;
    }
}
