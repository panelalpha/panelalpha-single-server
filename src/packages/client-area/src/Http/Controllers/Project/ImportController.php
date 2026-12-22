<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Http\Presenters\ServiceDomainPresenter;
use PanelAlpha\ClientArea\Http\Requests\Project\Import\ImportConnectionRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\Import\ImportDomainRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\Import\ImportStartRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\Import\ImportTestUrlRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\OnboardingGate;
use PanelAlpha\ClientArea\Projects\WordPressImportService;
use PanelAlpha\ClientArea\Projects\WordPressUrlProbe;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The Client Area's WordPress import (old `User\Instance\ImportController`).
 * Every route answers the old shape; {@see WordPressImportService} composes
 * the Engine calls.
 */
final class ImportController extends Controller
{
    use ResolvesAuthenticatedUser;

    public function __construct(
        private readonly WordPressImportService $imports,
        private readonly ProjectPresenter $projects,
        private readonly ServiceDomainPresenter $domains,
        private readonly OnboardingGate $gate,
    ) {}

    /**
     * GET /projects/import/test-wordpress-url – old `testWordpressUrl`:
     * the request (resolved, so validated, before this runs) checks the
     * address, {@see WordPressUrlProbe} whether WordPress answers there; the
     * connection test then logs in.
     */
    public function testUrl(ImportTestUrlRequest $request, WordPressUrlProbe $probe): JsonResponse
    {
        $params = $request->validated();
        $serviceId = Payload::int($params['service_id'] ?? null);

        return response()->json($probe->test(
            Payload::string($params['url'] ?? ''),
            Payload::nullableString($params['ip_address'] ?? null),
            $serviceId === null ? null : $this->gate->service($this->authenticatedUser($request), $serviceId),
        ));
    }

    /**
     * POST /projects/import/test-wordpress-connection – old
     * `testWordpressConnection`, after the plan's migrations type.
     */
    public function testConnection(ImportConnectionRequest $request): JsonResponse
    {
        $params = $request->validated();
        $service = $this->migrationsService($request, Payload::int($params['service_id'] ?? null) ?? 0);

        return response()->json($this->imports->testConnection($this->authenticatedUser($request), $service, $params));
    }

    /**
     * POST /projects/import/domain – old `createDomain`: the project on the
     * site's domain, as the old `DomainResource` `{id, domain}`, after the
     * plan's migrations type.
     */
    public function domain(ImportDomainRequest $request): JsonResponse
    {
        $params = $request->validated();
        $serviceId = Payload::int($params['service_id'] ?? null) ?? 0;
        $this->migrationsService($request, $serviceId);

        $application = $this->imports->createDomain(
            $this->authenticatedUser($request),
            $serviceId,
            Payload::string($params['url'] ?? ''),
        );

        RequestActivity::about($application);

        return response()->json(['data' => $this->domains->present($application)]);
    }

    /**
     * POST /projects/import/import – old `importWordpress`: the new project as
     * the old `InstanceResource` (201) with `meta.nameservers` (the single
     * server has none of its own), after the plan's migrations type and the
     * onboarding's shares.
     */
    public function store(ImportStartRequest $request): JsonResponse
    {
        $params = $request->validated();
        $this->migrationsService($request, Payload::int($params['service_id'] ?? null) ?? 0);

        $user = $this->authenticatedUser($request);
        $shares = $this->gate->shares($user, $params);
        $application = $this->imports->start($user, $params);
        $this->gate->share($user, $application, $shares);
        RequestActivity::about($application);

        return response()->json([
            'data' => $this->projects->present($application, $user),
            'meta' => ['nameservers' => []],
        ], 201);
    }

    /**
     * PUT /projects/{application}/import/quick-retry – old
     * `quickRetryImportWordpress`.
     */
    public function quickRetry(Request $request, Application $application): JsonResponse
    {
        if (! $this->imports->retry($application)) {
            throw ValidationException::withMessages([WordPressImportService::CANNOT_RETRY]);
        }

        return response()->json(['data' => $this->projects->present($application->refresh(), $this->authenticatedUser($request))]);
    }

    /**
     * One of the user's services (else 404) whose plan allows the WordPress
     * import (old `assertAllowsMigrations()`).
     */
    private function migrationsService(Request $request, int $serviceId): HostingService
    {
        $service = $this->gate->service($this->authenticatedUser($request), $serviceId);
        $this->gate->assertProjectType($service, ServiceOnboarding::TYPE_MIGRATIONS);

        return $service;
    }
}
