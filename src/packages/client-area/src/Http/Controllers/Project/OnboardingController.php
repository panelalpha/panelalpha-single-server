<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Http\Requests\Project\GitBranchesRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\InstallWordPressRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\PreviewEnvExampleRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\ProjectDeployKeyRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\ProjectDeployRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\UploadFilesRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\TestGitUrlRequest;
use PanelAlpha\ClientArea\Contracts\PreCreatedSites;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Projects\OnboardingDeployService;
use PanelAlpha\ClientArea\Projects\OnboardingGate;
use PanelAlpha\ClientArea\Projects\OnboardingService;
use PanelAlpha\ClientArea\Projects\OnboardingSshDeployService;
use PanelAlpha\ClientArea\Projects\WordPressInstallService;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\RequestBody;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;

/**
 * Source inspection before a project exists (onboarding):
 * test a git URL, list its branches and preview the expected env variables.
 *
 * Routes live under `/projects/...` and are registered before the
 * `{application}` binding routes so the literal segments are not swallowed by a
 * numeric id (there is no id here – the CA has no project yet).
 */
final class OnboardingController extends Controller
{
    use ResolvesAuthenticatedUser;

    /** The domain step's action (`client-area.hosting.services.domains.store`). */
    private const string PROJECT_CREATED = 'user.service.domain.create';

    public function __construct(
        private readonly OnboardingService $onboarding,
        private readonly OnboardingDeployService $deploySource,
        private readonly OnboardingSshDeployService $sshDeploy,
        private readonly ProjectPresenter $projects,
        private readonly WordPressInstallService $wordpress,
        private readonly OnboardingGate $gate,
        private readonly PreCreatedSites $preCreated,
        private readonly ServiceStatusGate $status,
        private readonly RequestActivity $activity,
        private readonly ApplicationRepository $applications,
    ) {}

    public function testGitUrl(TestGitUrlRequest $request): JsonResponse
    {
        $params = $request->validated();

        return response()->json($this->onboarding->testGitUrl(
            Payload::string($params['repo_url'] ?? ''),
            Payload::nullableString($params['token'] ?? null),
        ));
    }

    public function gitBranches(GitBranchesRequest $request): JsonResponse
    {
        $params = $request->validated();

        return response()->json($this->onboarding->gitBranches(
            Payload::string($params['repo_url'] ?? ''),
            Payload::nullableString($params['token'] ?? null),
        ));
    }

    public function previewEnvExample(PreviewEnvExampleRequest $request): JsonResponse
    {
        $params = $request->validated();

        // Git source only: the files flow has no project to read the archive
        // from yet (the CA tolerates has_example:false).
        return response()->json($this->onboarding->previewEnvExample([
            'repo_url' => Payload::nullableString($params['repo_url'] ?? null),
            'token' => Payload::nullableString($params['token'] ?? null),
            'branch' => Payload::nullableString($params['branch'] ?? null),
        ]));
    }

    /**
     * POST /projects/upload-files (and the /instances alias): the raw body is
     * stored in the DinD project the files-source domain step created; the CA
     * sends `service_id`, `domain_id` and `filename` as query parameters and
     * reads `response.data.remote_filepath`. The old route had no privilege.
     */
    public function uploadFiles(UploadFilesRequest $request): JsonResponse
    {
        $params = $request->validated();
        $user = $this->authenticatedUser($request);
        $this->refuseInactiveService($user, $params);
        $service = $this->gate->service($user, Payload::int($params['service_id'] ?? null) ?? 0);
        $this->gate->assertDomainOfService($user, $service, $params['domain_id'] ?? null);

        $result = RequestBody::using(
            $request,
            fn ($contents): array => $this->deploySource->uploadFiles($user, $params, $contents),
        );
        RequestActivity::about($this->applications->findForUser($user, Payload::int($params['domain_id'] ?? null) ?? 0));

        return response()->json($result);
    }

    /**
     * POST /projects/deploy (and the /instances alias): start the files-source
     * install deploy, or attach a git source to the container project the domain
     * step created, and answer the old `InstanceResource` shape. The user-level
     * `service.create_instance` privilege is the `privilege-user:` route
     * middleware's, checked before validation. The plan's project types and the
     * onboarding's shares as the old `deploy()`.
     */
    public function deploy(ProjectDeployRequest $request): JsonResponse
    {
        $params = $request->validated();
        $user = $this->authenticatedUser($request);
        $this->refuseInactiveService($user, $params);
        $git = ($params['source_type'] ?? null) === 'git';
        $this->assertPlanAllows($user, $params, $git ? ServiceOnboarding::TYPE_GIT : ServiceOnboarding::TYPE_FILES);
        $shares = $this->gate->shares($user, $params);

        $start = $git ? $this->deploySource->startFromGit($user, $params) : null;
        $application = $start !== null ? $start->application : $this->deploySource->deployFromFiles($user, $params);
        $this->gate->share($user, $application, $shares);
        $this->logProject($request, $application, $params);

        $project = $this->projects->present($application, $user);
        if ($start?->taskId !== null) {
            $project = self::withStartedBranch($project, Payload::nullableString($params['branch'] ?? null));
        }

        return response()->json(['data' => $project]);
    }

    /**
     * The branch the Engine accepted, until the next sync mirrors it; a branch
     * the mirror already shows is left as it is.
     *
     * @param  array<string, mixed>  $project
     * @return array<string, mixed>
     */
    private static function withStartedBranch(array $project, ?string $branch): array
    {
        if ($branch === null || $branch === '') {
            return $project;
        }
        if (is_array($project['source'] ?? null) && ($project['source']['branch'] ?? null) === null) {
            $project['source']['branch'] = $branch;
        }
        if (is_array($project['git_repository'] ?? null) && ($project['git_repository']['connected'] ?? null) === true
            && ($project['git_repository']['branch'] ?? null) === null) {
            $project['git_repository']['branch'] = $branch;
        }

        return $project;
    }

    /**
     * POST /projects/deploy-key (and the /instances alias): the wizard's
     * "Generate key" for a private SSH repository. Creates the container
     * project without a repository, or reuses the domain step's, and answers
     * it together with its deploy key (git-deploy-keys). The git project type
     * and the onboarding's `shared_access` as in `deploy()`.
     */
    public function deployKey(ProjectDeployKeyRequest $request): JsonResponse
    {
        $params = $request->validated();
        $user = $this->authenticatedUser($request);
        $this->assertPlanAllows($user, $params, ServiceOnboarding::TYPE_GIT);
        $shares = $this->gate->shares($user, $params);

        $result = $this->sshDeploy->create($user, $params);
        $this->gate->share($user, $result['application'], $shares);
        $this->logProject($request, $result['application'], $params);

        return response()->json(['data' => [
            'project' => $this->projects->present($result['application'], $user),
            'deploy_key' => $result['deploy_key'],
        ]]);
    }

    /**
     * POST /projects/install: the CA's "Install WordPress" create on the
     * classic project its domain step created (`domain_id`). Queues the install
     * and answers the old 201 `InstanceResource` with
     * `async_status.installation: in_progress`; the CA waits for
     * `user.instance.installation_finished|failed`. The plan's project types
     * and the onboarding's shares as the old `install()`.
     */
    public function install(InstallWordPressRequest $request): JsonResponse
    {
        $params = $request->validated();
        $user = $this->authenticatedUser($request);
        // The install writes to an existing project (`domain_id`) that no route
        // parameter names, so the service status middleware does not see it.
        $refusal = $this->status->serviceRefusal($user, Payload::int($params['service_id'] ?? null) ?? 0);
        if ($refusal !== null) {
            abort(403, $refusal);
        }
        $service = $this->assertPlanAllows($user, $params, ServiceOnboarding::TYPE_WORDPRESS);
        $shares = $this->installShares($user, $params);

        $application = $this->preCreated->take($user, $service, $params) ?? $this->wordpress->start($user, $params);
        $this->gate->share($user, $application, $shares);
        RequestActivity::about($application);

        return response()->json(['data' => $this->projects->present($application, $user)], 201);
    }

    /**
     * The request's entry is about the project. Without a domain step the
     * request made the project too, which is logged as that step is.
     *
     * @param  array<string, mixed>  $params
     */
    private function logProject(Request $request, Application $application, array $params): void
    {
        RequestActivity::about($application);
        if ((Payload::int($params['domain_id'] ?? null) ?? 0) > 0) {
            return;
        }

        $this->activity->record(
            $request,
            self::PROJECT_CREATED,
            $this->authenticatedUser($request)->getAuthIdentifier(),
            $application->id,
            null,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<string>
     *
     * @throws ValidationException
     */
    private function installShares(Authenticatable $user, array $params): array
    {
        try {
            return $this->gate->shares($user, $params);
        } catch (ValidationException $e) {
            $this->wordpress->recordRefusedForm($user, Payload::int($params['domain_id'] ?? null), $e);

            throw $e;
        }
    }

    /**
     * The upload and the deploy write into the domain step's project, which no
     * route parameter names, so the service status middleware never sees them.
     *
     * @param  array<string, mixed>  $params
     */
    private function refuseInactiveService(Authenticatable $user, array $params): void
    {
        $refusal = $this->status->serviceRefusal($user, Payload::int($params['service_id'] ?? null) ?? 0);
        if ($refusal !== null) {
            abort(403, $refusal);
        }
    }

    /**
     * The request's `service_id` is one of the user's services (else 404) and
     * its plan offers the project type.
     *
     * @param  array<string, mixed>  $params
     * @param  ServiceOnboarding::TYPE_*  $type
     */
    private function assertPlanAllows(Authenticatable $user, array $params, string $type): HostingService
    {
        $service = $this->gate->service($user, Payload::int($params['service_id'] ?? null) ?? 0);
        $this->gate->assertProjectType($service, $type);
        // The project in `domain_id` is the named service's.
        $this->gate->assertDomainOfService($user, $service, $params['domain_id'] ?? null);

        return $service;
    }
}
