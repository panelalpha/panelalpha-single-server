<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Http\Requests\Project\RedeployRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\RedeployUploadRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ClassicOnboardingState;
use PanelAlpha\ClientArea\Projects\DeployService;
use PanelAlpha\ClientArea\Support\RequestBody;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;

/**
 * Deploy actions for custom (deploy) projects: cancel,
 * redeploy, retry-install and archive upload. The read side (history and the
 * live view) is `DeployHistoryController`, read from the Engine.
 *
 * WordPress projects are rejected 422, as the CA only shows the tab for
 * `type === custom`.
 */
final class DeployController extends Controller
{
    use ResolvesAuthenticatedUser;

    public const STILL_STARTING = 'The first deploy of this project is still starting. Cancel it again in a moment.';

    public function __construct(
        private readonly DeployService $deploys,
        private readonly ProjectPresenter $projects,
    ) {}

    public function cancel(Application $application): JsonResponse
    {
        // The classic onboarding project is being replaced by the git one and
        // nothing exists on the Engine to cancel yet: the Engine's "nothing
        // runs" 409 (the CA keeps polling), not "container projects only".
        if (ClassicOnboardingState::isReplacing($application)) {
            throw new EngineRequestException(409, self::STILL_STARTING);
        }
        $this->assertCustom($application);

        // 409 (nothing running) bubbles through to the CA, which keeps polling.
        $result = (new ProjectsApi($application->engine()))->cancelDeploy($application->engineProject());

        return response()->json(['data' => ['cancelled' => (bool) ($result['cancelled'] ?? true)]]);
    }

    /**
     * POST /projects/{application}/redeploy – the old RedeployController::store.
     * Returns 202 with the panel deploy-log id and the target project id.
     */
    public function redeploy(RedeployRequest $request, Application $application): JsonResponse
    {
        $result = $this->deploys->redeploy($application, $request->validated());

        return response()->json($result, 202);
    }

    /**
     * PUT /projects/{application}/retry-install – retry a failed deploy of a
     * custom project (old InstanceController::retryInstall). Returns the project
     * so the CA can follow the new deploy.
     */
    public function retryInstall(Request $request, Application $application): JsonResponse
    {
        $application = $this->deploys->retryInstall($application, clientAreaRetry: true);

        return response()->json(['data' => $this->projects->presentInstalling($application, $this->authenticatedUser($request))]);
    }

    /**
     * POST /projects/{application}/deploy/upload – stage an uploaded archive in
     * the project home and return its `remote_filepath` for the redeploy. The CA
     * sends the raw body (`application/octet-stream`) with `?filename=`.
     */
    public function upload(RedeployUploadRequest $request, Application $application): JsonResponse
    {
        // Buffered, not php://input, so a 250 MB archive never sits on the PHP
        // heap and the multipart call carries a Content-Length.
        $result = RequestBody::using(
            $request,
            fn ($contents): array => $this->deploys->uploadArchive($application, $request->validated(), $contents),
        );

        return response()->json($result);
    }

    private function assertCustom(Application $application): void
    {
        // Deploy-log/deploy-cancel are container (DinD) only on the Engine; a
        // classic project is refused up front. A row the Engine has not
        // described yet (created seconds ago, its first deploy running) is not
        // known to be classic: the Engine answers for it.
        if ($application->isMirrored() && ! $application->isContainer()) {
            abort(422, 'Deploys can be cancelled for container projects only.');
        }
    }
}
