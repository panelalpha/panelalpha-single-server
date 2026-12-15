<?php

namespace PanelAlpha\Community\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Settings\PanelEditionRefusal;
use PanelAlpha\ClientArea\Settings\PanelEditionSwitch;

/**
 * The owner switches the Community image to Single Server Pro or Business
 * through the Engine that runs the panel ({@see PanelEditionSwitch}).
 *
 *   GET  /api/community/panel-edition  the edition, the targets and the last switch
 *   POST /api/community/panel-edition  `{edition}`: 202 with the Engine's queued run
 */
final class PanelEditionController extends Controller
{
    public function __construct(
        private readonly PanelEditionSwitch $switch,
        private readonly PanelEdition $edition,
    ) {}

    public function show(): JsonResponse
    {
        try {
            return new JsonResponse($this->switch->status($this->edition->edition()));
        } catch (PanelEditionRefusal $refusal) {
            return $refusal->render();
        }
    }

    public function update(Request $request): JsonResponse
    {
        try {
            return new JsonResponse($this->switch->start($this->edition->edition(), $request->input('edition')), 202);
        } catch (PanelEditionRefusal $refusal) {
            return $refusal->render();
        }
    }
}
