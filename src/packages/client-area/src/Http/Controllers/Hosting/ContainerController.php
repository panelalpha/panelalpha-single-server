<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Route;
use PanelAlpha\ClientArea\Containers\ContainerService;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Hosting\ProxyRuleService;
use PanelAlpha\ClientArea\Http\Presenters\ContainerPresenter;
use PanelAlpha\ClientArea\Http\Requests\Hosting\ContainerActionRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\ContainerServiceActionRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\ProxyRuleRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\ProxyRuleUpdateRequest;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesUserService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * Service-level proxy rules and containers for the virtual service. In
 * single-server the service's accounts are the user's projects,
 * so the `{accountId}` path segment is the project id.
 */
final class ContainerController extends Controller
{
    use ResolvesAuthenticatedUser;
    use ResolvesUserService;

    public function __construct(
        private readonly ProxyRuleService $proxyRules,
        private readonly ContainerService $containers,
        private readonly ContainerPresenter $presenter,
        private readonly ApplicationRepository $applications,
        private readonly AccessResolver $access,
    ) {}

    public function proxyRules(Request $request, int $service): JsonResponse
    {
        $hostingService = $this->userService($request, $service);

        return response()->json(['data' => $this->proxyRules->list($this->authenticatedUser($request), $hostingService)]);
    }

    public function createProxyRule(ProxyRuleRequest $request, int $service): JsonResponse
    {
        $hostingService = $this->userService($request, $service);
        $this->proxyRules->create($this->authenticatedUser($request), $request->validated(), $hostingService);

        return response()->json(['success' => true], 201);
    }

    public function updateProxyRule(ProxyRuleUpdateRequest $request, int $service, int $ruleId): JsonResponse
    {
        $hostingService = $this->userService($request, $service);
        $this->proxyRules->update($this->authenticatedUser($request), $ruleId, $request->validated(), $hostingService);

        return response()->json(['success' => true]);
    }

    public function deleteProxyRule(Request $request, int $service, int $ruleId): JsonResponse
    {
        $hostingService = $this->userService($request, $service);
        $this->proxyRules->delete($this->authenticatedUser($request), $ruleId, $hostingService);

        return response()->json(['success' => true]);
    }

    public function containers(Request $request, int $service): JsonResponse
    {
        $hostingService = $this->userService($request, $service);

        // Containers only exist for container (DinD) projects; a broken project
        // never fails the list and an Engine that does not answer answers the
        // panel's 503 (ContainerService fan-out).
        $accountId = $request->filled('account') ? $request->integer('account') : null;

        // Only the projects of the service in the path.
        return response()->json(['data' => $this->presenter->groups($this->containers->groupsFor($this->authenticatedUser($request), $accountId, $hostingService))]);
    }

    public function containerAction(ContainerActionRequest $request, int $service, int $accountId): JsonResponse
    {
        $application = $this->resolvedContainerApplication($request, $this->userService($request, $service), $accountId);

        $this->logFor($request, $application, $request->validated());

        // The Engine answers bare `{exit_code, stdout, stderr}`; proxy it.
        $result = $this->containers->projectAction($application, $request->engineParams());

        return response()->json($result->json(), $result->status());
    }

    public function serviceAction(ContainerServiceActionRequest $request, int $service, int $accountId, string $container): JsonResponse
    {
        $application = $this->resolvedContainerApplication($request, $this->userService($request, $service), $accountId);

        $this->logFor($request, $application, [...$request->validated(), 'container' => $container]);

        $result = $this->containers->serviceAction($application, $container, $request->validated());

        return response()->json($result->json(), $result->status());
    }

    public function containerLogs(Request $request, int $service, int $accountId, string $container): JsonResponse
    {
        // The logs show what the containers print (env values, tokens), so they
        // need the same `hosting.manage_containers` privilege as the actions.
        $application = $this->resolvedContainerApplication($request, $this->userService($request, $service), $accountId);

        // Old service-name guard and 500-line cap
        // (ServiceContainerController::logs:215-219).
        abort_unless(preg_match('/^[a-zA-Z0-9_-]+$/', $container) === 1, 422, 'Invalid service name');

        // Container logs are DinD-only.
        abort_if(! $application->isContainer(), 422, 'Container logs are available for container projects only.');

        // The old panel's `(int)` cast, not `is_numeric`; the array branch spells
        // the cast out so Psalm's RiskyCast stays quiet.
        $linesQuery = $request->query('lines', 200);
        $lines = min(is_array($linesQuery) ? (int) ($linesQuery !== []) : (int) $linesQuery, 500);

        return response()->json(['data' => $this->containers->logs($application, $container, $lines)]);
    }

    /**
     * The activity log takes the project from the route's {application}, which
     * these routes name {accountId}.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function logFor(Request $request, Application $application, array $payload): void
    {
        $route = $request->route();
        if ($route instanceof Route) {
            $route->setParameter('application', $application);
        }

        RequestActivity::attach($payload);
    }

    /**
     * Resolve the {accountId} project and enforce the old
     * `hosting.manage_containers` privilege on it.
     */
    private function resolvedContainerApplication(Request $request, HostingService $service, int $accountId): Application
    {
        $user = $this->authenticatedUser($request);
        $application = $this->serviceApplication($request, $service, $accountId);

        abort_unless(
            $this->access->allows($user, $application, 'hosting.manage_containers'),
            403,
            'You do not have permission to perform this action.',
        );

        return $application;
    }

    /**
     * The {accountId} project, one of the {service}'s own: a project of the
     * user's other service answers 404 as a foreign one does.
     */
    private function serviceApplication(Request $request, HostingService $service, int $accountId): Application
    {
        $application = $this->applications->findForUser($this->authenticatedUser($request), $accountId);
        abort_if(app(ServiceDirectory::class)->applicationsOf($service, [$application]) === [], 404);

        return $application;
    }
}
