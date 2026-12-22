<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\PreCreatedSites;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesUserService;
use PanelAlpha\ClientArea\Http\Presenters\ServiceDomainPresenter;
use PanelAlpha\ClientArea\Http\Requests\Hosting\ServiceDomainStoreRequest;
use PanelAlpha\ClientArea\Jobs\Application\FollowDomainCreateJob;
use PanelAlpha\ClientArea\Jobs\Application\FollowFilesCreateJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\OnboardingDomainStep;
use PanelAlpha\ClientArea\Provisioning\ProvisionResult;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\QueryString;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;

/**
 * Onboarding domain step of the virtual service. The
 * single-server CA picks a domain here and creates the project from it; the
 * panel-side checks (syntax, taken, the plan's blacklists) run before the
 * Engine is asked. A plan that does not ask for a domain gets one generated.
 */
final class ServiceDomainController extends Controller
{
    use ResolvesAuthenticatedUser;
    use ResolvesUserService;

    /** Old `api/custom_validation.domain_name_not_available` (custom_validation.php:12). */
    public const string NOT_AVAILABLE = OnboardingDomainStep::NOT_AVAILABLE;

    public function __construct(
        private readonly DomainValidation $validation,
        private readonly ApplicationRepository $applications,
        private readonly OnboardingDomainStep $domainStep,
        private readonly ServiceDomainPresenter $presenter,
        private readonly ServiceDirectory $services,
        private readonly ServiceOnboarding $onboarding,
        private readonly PreCreatedSites $preCreated,
    ) {}

    /**
     * GET /services/{id}/domains – every domain across the user's projects.
     */
    public function index(Request $request, int $service): JsonResponse
    {
        $hostingService = $this->userService($request, $service);

        // The CA sends `search_term` and `per_page=100` (`ServiceDomainsMixin`);
        // each row is the old DomainResource shape, with `id`.
        $search = strtolower(trim(QueryString::from($request, 'search_term')));

        $data = [];
        $applications = array_values($this->applications->forUser($this->authenticatedUser($request))->all());
        foreach ($this->services->applicationsOf($hostingService, $applications) as $application) {
            // The old `www.`-less domain, searched as shown.
            $domain = (string) ($application->presentedDomain() ?? '');
            if ($domain === '' || ($search !== '' && ! str_contains(strtolower($domain), $search))) {
                continue;
            }
            // The old DomainResource shape: `{id, domain}` only.
            $data[] = ['id' => $application->id, 'domain' => $domain];
        }

        return response()->json(['data' => $data]);
    }

    /**
     * GET /services/{id}/domains/validate?domain= – plain "can this be used".
     */
    public function validate(Request $request, int $service): JsonResponse
    {
        $hostingService = $this->userService($request, $service);

        $this->domainStep->assertDomainAllowed($this->authenticatedUser($request), $hostingService, QueryString::from($request, 'domain'));

        return response()->json(['success' => true]);
    }

    /**
     * GET /services/{id}/domains/verify?domain= – DNS-transfer verification
     * state. The Engine has no "can host this domain" check, so no record is
     * needed; whether a transfer is allowed is the plan's.
     */
    public function verify(Request $request, int $service): JsonResponse
    {
        $hostingService = $this->userService($request, $service);

        $this->validation->assertAvailable($this->authenticatedUser($request), QueryString::from($request, 'domain'));

        return response()->json([
            'verification_allowed' => $this->onboarding->homeFields($hostingService)['onboarding']['domain_transfer_enabled'],
            'verification_required' => false,
            'verification_record' => null,
        ]);
    }

    /**
     * POST /services/{id}/domains – the onboarding domain step: create the
     * project on the Engine for the chosen domain ({@see OnboardingDomainStep},
     * which other project creates for a domain run too). The old route checked
     * `service.create_instance` in middleware before validation; the
     * `privilege-user:` route middleware does the same.
     */
    public function store(ServiceDomainStoreRequest $request, int $service): JsonResponse
    {
        $hostingService = $this->userService($request, $service);

        $params = $request->validated();

        // A ready site's domain instead of a new project; the install that
        // follows hands the site over.
        if (($params['source_type'] ?? null) === null && trim(Payload::string($params['domain'] ?? '')) === '') {
            $site = $this->preCreated->offer($hostingService);
            if ($site !== null) {
                RequestActivity::about($site);

                return response()->json(['data' => $this->presenter->present($site)], 202);
            }
        }

        $result = $this->domainStep->create($this->authenticatedUser($request), $hostingService, $params);
        $application = self::followCreate($result, Payload::nullableString($params['source_type'] ?? null));

        RequestActivity::about($application);

        // The old `{id, domain}` shape, never the raw Application model.
        return response()->json(['data' => $this->presenter->present($application)], 202);
    }

    /**
     * Files-source onboarding: the Engine queues the create behind other
     * deploys, so a job follows the task and marks the project for files
     * onboarding; until then the upload answers "still being created". A
     * synchronous queue has already followed the task, so the row is read
     * again. A plain domain step's create is followed to tell its failure.
     */
    private static function followCreate(ProvisionResult $result, ?string $sourceType): Application
    {
        $application = $result->application;
        if ($sourceType === 'files') {
            FollowFilesCreateJob::begin($application, $result->taskId);

            return $application->fresh() ?? $application;
        }
        if ($sourceType === null && $result->taskId !== null) {
            FollowDomainCreateJob::dispatch($application->id, $result->taskId);
        }

        return $application;
    }
}
