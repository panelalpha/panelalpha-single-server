<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Access\Capability;
use PanelAlpha\ClientArea\Access\EditionMode;
use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Hosting\SslCertificateService;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\EngineClient\Api\ServerApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * Hosting endpoints that are not tied to one project:
 * the SSL provider list and the Engine metrics the CA's server graphs read.
 */
final class HostingInfoController extends Controller
{
    use ResolvesAuthenticatedUser;

    public function __construct(
        private readonly SslCertificateService $certificates,
        private readonly EngineResolver $engines,
        private readonly PanelEdition $edition,
        private readonly ClientAreaCapabilities $capabilities,
    ) {}

    public function sslOffer(): JsonResponse
    {
        return response()->json(['data' => $this->certificates->sslOffer()]);
    }

    /**
     * GET /server/metrics/{period} – current | last-5-minutes | last-hour |
     * last-12-hours. The Engine serves the whole Engine, not one project:
     * the Community panel's "My Server" Usage page (old
     * `User\SingleServer\ServerController`). Only a user whose `/home`
     * offers the server's metrics (`capabilities.server_metrics`) reads them:
     * the Community panel's owner, who administers the server. A client of a
     * paid edition shares the server, so its figures are not theirs to see,
     * and a multi-server edition has no one server; both get 404.
     */
    public function metrics(Request $request, string $period): JsonResponse
    {
        abort_if(EditionMode::isMultiServer($this->edition->edition()), 404);
        $user = $this->panelUser($request);
        // `server_metrics` needs nothing of the `/home` `app` block.
        abort_unless(($this->capabilities->capabilities($user, [])[Capability::SERVER_METRICS] ?? false) === true, 404);

        $api = new ServerApi($this->engines->forEngine($this->engines->defaultEngineId()));

        return response()->json(['data' => $api->metrics($period)]);
    }
}
