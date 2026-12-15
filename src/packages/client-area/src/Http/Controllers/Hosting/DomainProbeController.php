<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Hosting\DetectedCertificates;
use PanelAlpha\ClientArea\Hosting\DomainProbe;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesUserService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\QueryString;

/**
 * The panel-side domain/certificate probe routes. Every certificate read goes
 * through the Engine's `ssl-check`; the reachability probe stays panel-side.
 */
final class DomainProbeController extends Controller
{
    use ResolvesAuthenticatedUser;
    use ResolvesUserService;

    public function __construct(
        private readonly DomainProbe $probe,
        private readonly ApplicationRepository $applications,
    ) {}

    /**
     * GET /projects/onboarding/ssl-certificate?domain= – what the domain
     * serves (Engine `ssl-check`). The two keys sit at the top level of the body,
     * as the old panel answered them. The name is validated (no IP literals) and
     * scoped to the user's domains.
     */
    public function detectedSslCertificate(Request $request): JsonResponse
    {
        $domain = QueryString::from($request, 'domain');

        // The reader only sees the mirror - no Engine sync on a polling route.
        $applications = $this->applications->forUser($this->authenticatedUser($request), refresh: false);

        $name = $this->probe->assertKnownDomain($domain, self::domainsOf($applications));
        // What the domain serves, checked by the owning project's Engine.
        $certificate = $this->probe->certificate($name, $this->probe->ownerOf($domain, $applications));

        return response()->json([
            'is_ssl_certificate_detected' => $certificate !== null,
            'ssl_certificate' => $certificate,
        ]);
    }

    /**
     * GET /services/{id}/domains/resolve?domain= – whether the domain resolves
     * to the Engine. The CA only needs a boolean.
     */
    public function resolve(Request $request, int $service): JsonResponse
    {
        $this->userService($request, $service);

        // A CA polling route: read the mirror, never sync.
        $applications = $this->applications->forUser($this->authenticatedUser($request), refresh: false);

        $domain = QueryString::from($request, 'domain');
        $owner = $this->probe->ownerOf($domain, $applications);

        return response()->json(['is_resolved' => $this->probe->resolves($domain, self::domainsOf($applications), $owner)]);
    }

    /**
     * GET /ssl/certificate/detected?domain= – the certificate one of the
     * project's domains really serves (Engine `ssl-check`), with its verdict.
     */
    public function detectedSslCert(Request $request, Application $application): JsonResponse
    {
        $domain = QueryString::from($request, 'domain');
        $certificate = $this->probe->certificateForDomain($application, $domain);
        DetectedCertificates::remember($application, $domain, $certificate);

        return response()->json(['data' => $certificate]);
    }

    /**
     * The main domains of the user's projects.
     *
     * @param  Collection<int, Application>  $applications
     * @return list<string>
     */
    private static function domainsOf(Collection $applications): array
    {
        /** @var list<string> */
        return $applications->toBase()
            ->map(static fn (Application $application): string => (string) ($application->domain ?? ''))
            ->filter()
            ->values()
            ->all();
    }
}
