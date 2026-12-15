<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Http\JsonResponse;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Models\Application;

/**
 * `POST /server-accounts/{id}/control-panel-sso-url` (old
 * `User\ServerAccountController::controlPanelSsoUrl()`): the one-time URL the
 * Client Area opens to sign the user in to the account's control panel.
 */
final class ControlPanelSsoController
{
    public function __invoke(Application $application, ServerTypes $servers): JsonResponse
    {
        return new JsonResponse(['data' => ['url' => $servers->controlPanelSsoUrl($application)]]);
    }
}
