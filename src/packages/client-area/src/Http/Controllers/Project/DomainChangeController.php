<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Http\Requests\Project\ChangeDomainRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\ChangeSubdomainRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\DomainChangeService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\PresentedDomain;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;

/**
 * Changing a project's main domain. The CA sends the new
 * domain; the Engine renames it and the fresh project is returned.
 */
final class DomainChangeController extends Controller
{
    use ResolvesAuthenticatedUser;

    public function __construct(
        private readonly DomainChangeService $domains,
        private readonly ProjectPresenter $presenter,
    ) {}

    public function options(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->domains->options($application)]);
    }

    public function changeToDomain(ChangeDomainRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $from = $application->url();

        $domain = $this->domains->changeToDomain($application, Payload::string($params['domain'] ?? ''), $this->authenticatedUser($request));

        $this->logDomainChange($application, $from, $domain);

        return $this->renamed($request, $application);
    }

    /**
     * The CA sends `{subdomain, domain}` and the panel builds `subdomain.domain`
     * (SetYourDomainModal.vue:767; old ChangeDomainController::changeToSubdomain).
     */
    public function changeToSubdomain(ChangeSubdomainRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $from = $application->url();

        $domain = $this->domains->changeToSubdomain(
            $application,
            Payload::string($params['subdomain'] ?? ''),
            Payload::string($params['domain'] ?? ''),
            $this->authenticatedUser($request),
        );

        $this->logDomainChange($application, $from, $domain);

        return $this->renamed($request, $application);
    }

    /**
     * The activity entry's project, in the old `InstanceResource::toPayload()`
     * keys: the Admin Area's logs render "#<id> <url> to <domain>", so `id` and
     * `url` (the address before the change) are needed too.
     */
    private function logDomainChange(Application $application, string $from, string $domain): void
    {
        RequestActivity::attach([
            RequestActivity::projectKey($application->id) => [
                'id' => $application->id,
                'name' => $application->name,
                'url' => $from,
                // The old payload carried the `www.`-less domain.
                'domain' => PresentedDomain::of($domain),
            ],
        ]);
    }

    /**
     * The service persisted the Engine's synchronous rename answer before
     * answering, so the refreshed row already carries the new domain.
     */
    private function renamed(Request $request, Application $application): JsonResponse
    {
        return response()->json(['data' => $this->presenter->present($application->refresh(), $this->authenticatedUser($request))]);
    }
}
