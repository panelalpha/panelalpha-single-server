<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * A project's visitor statistics from a report provider other than the
 * Engine's AWStats (the paid product's Google Analytics). Every answer is null
 * when there is none, and the Engine answers then.
 */
interface VisitorStatistics
{
    /**
     * `GET /projects/{id}/reporting/visitors/{period}` in the old
     * `getVisitors()` shape (`visits`, `visits_length`).
     *
     * @return array<array-key, mixed>|null
     */
    public function visitors(Application $application, string $period): ?array;

    /**
     * `GET /projects/{id}/reporting/{type}/{period}`: a `visits-by-*` list.
     *
     * @return array<array-key, mixed>|null
     */
    public function breakdown(Application $application, string $type, string $period): ?array;

    /**
     * The project payload's `stats.visitors` (`unique`, `total`,
     * `unique_lastmonth`, `total_lastmonth` of the last 30 days and the 30
     * before), read without a provider call.
     *
     * @return array<string, mixed>|null
     */
    public function summary(Application $application): ?array;
}
