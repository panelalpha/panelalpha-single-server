<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ReportingService;

/**
 * Bandwidth and visitor reporting for a project, backed
 * by the Engine's AWStats endpoints. Reads keep the old `general.view_reports`
 * privilege. Each report takes an optional `domain`, one of the project's
 * domains ({@see domains()}).
 */
final class ReportingController extends Controller
{
    public function __construct(private readonly ReportingService $reporting) {}

    /** The domains the reports can be asked for, the project's own first. */
    public function domains(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->reporting->domains($application)]);
    }

    public function bandwidth(Request $request, Application $application, string $period): JsonResponse
    {
        $this->assertPeriod($period);
        $domain = $this->reporting->domainOf($application, $request->query('domain'));

        return response()->json(['data' => $this->reporting->bandwidth($application, $period, $domain)]);
    }

    public function visitors(Request $request, Application $application, string $period): JsonResponse
    {
        $this->assertPeriod($period);
        $domain = $this->reporting->domainOf($application, $request->query('domain'));

        return response()->json(['data' => $this->reporting->visitors($application, $period, $domain)]);
    }

    public function breakdown(Request $request, Application $application, string $type, string $period): JsonResponse
    {
        $this->assertPeriod($period);
        $domain = $this->reporting->domainOf($application, $request->query('domain'));

        // Unknown dimensions answer empty (e.g. device / device-brand, which the Engine does not report).
        return response()->json(['data' => $this->reporting->breakdown($application, $type, $period, $domain)]);
    }

    private function assertPeriod(string $period): void
    {
        abort_unless(in_array($period, ['last-week', 'last-month', 'last-year'], true), 404);
    }
}
