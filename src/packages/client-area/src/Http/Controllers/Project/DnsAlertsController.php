<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Models\Application;

/**
 * PUT /projects/{id}/dns/alerts/enable|disable (old route privilege
 * `general.change_domain`): the CA's DNS badge dismiss flag, stored on the
 * project and presented as `details.dns_alerts_enabled`. Panel-side on
 * purpose: the old panel never alerted either.
 */
final class DnsAlertsController extends Controller
{
    public function enable(Application $application): JsonResponse
    {
        return $this->set($application, true);
    }

    public function disable(Application $application): JsonResponse
    {
        return $this->set($application, false);
    }

    private function set(Application $application, bool $enabled): JsonResponse
    {
        $application->forceFill(['dns_alerts_enabled' => $enabled])->save();

        return response()->json(['data' => $enabled]);
    }
}
