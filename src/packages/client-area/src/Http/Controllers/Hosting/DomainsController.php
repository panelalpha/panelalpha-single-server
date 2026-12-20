<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\EnginePath;
use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Hosting\PhpSettingsService;
use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Hosting\SslCertificateService;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Http\Requests\Hosting\DomainStoreRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\DomainUpdateRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\PhpSettingsRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\PhpVersionRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\SslCertificateRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\SslOrderRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\SslSettingsRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\DomainName;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\QueryString;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;

/**
 * Domains, SSL, PHP version/settings and usage for one server account.
 * Backed by the Engine `E:/domains/*`, `E/php/*` and `E:/usage`.
 */
final class DomainsController extends Controller
{
    use ResolvesAuthenticatedUser;

    public const string CREATE_LOCK = 'domains:create:';

    /** Longer than an add that waits for a slow Engine's listing. */
    public const int CREATE_LOCK_SECONDS = 300;

    public const string CREATE_RUNNING = 'This domain is already being added. Wait until that finishes.';

    public function __construct(
        private readonly ServerAccountService $service,
        private readonly PhpSettingsService $php,
        private readonly SslCertificateService $certificates,
    ) {}

    public function index(Request $request, Application $application, AccessResolver $access): JsonResponse
    {
        $answer = $this->service->domains($application);
        // The domain type decides the capability, and so does the user: a
        // plan or a share without `hosting.manage_ssl` is refused every SSL
        // write, so the list must not say SSL can be managed.
        if (! $access->allows($this->authenticatedUser($request), $application, 'hosting.manage_ssl')) {
            foreach ($answer['data'] as $i => $domain) {
                $capabilities = Payload::object($domain['capabilities'] ?? null);
                $capabilities['can_manage_ssl'] = false;
                $answer['data'][$i]['capabilities'] = $capabilities;
            }
        }

        return response()->json($answer);
    }

    public function store(DomainStoreRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        // Two identical adds at once would both pass the Engine's duplicate
        // check and the project would get the domain twice.
        $lock = Cache::lock(self::CREATE_LOCK.$application->id.':'.sha1(DomainName::of(Payload::string($params['domain'] ?? null))), self::CREATE_LOCK_SECONDS);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['domain' => [self::CREATE_RUNNING]])->status(409);
        }

        try {
            $created = $this->service->createDomain($application, $params, $this->authenticatedUser($request));
        } finally {
            $lock->release();
        }
        if (! $created) {
            // The Engine is still adding it (and may yet drop it): under way, not done.
            return response()->json(['success' => true, 'pending' => true, 'message' => ServerAccountService::DOMAIN_CREATE_PENDING], 202);
        }

        return response()->json(['success' => true]);
    }

    public function update(DomainUpdateRequest $request, Application $application, string $domain, AccessResolver $access): JsonResponse
    {
        $params = $request->params();
        // A domain update may also set the forced HTTPS redirect, the switch
        // of the Security page's own route (PUT /ssl/settings/{domain}); it
        // needs what that route needs, so a plan that switches the page off
        // is refused here too, before the Engine is called.
        if (array_key_exists('force_https_redirect', $params)) {
            $user = $this->authenticatedUser($request);
            foreach (Privileges::FORCED_HTTPS as $privilege) {
                abort_unless($access->allows($user, $application, $privilege), 403, 'You do not have permission to perform this action.');
            }
        }

        $this->service->updateDomain($application, $domain, $params, $this->authenticatedUser($request));

        return response()->json(['success' => true]);
    }

    public function destroy(Application $application, string $domain): JsonResponse
    {
        if (! $this->service->deleteDomain($application, $domain)) {
            // The Engine is still removing it: under way, not failed.
            return response()->json(['success' => true, 'pending' => true, 'message' => ServerAccountService::DOMAIN_DELETE_PENDING], 202);
        }

        return response()->json(['success' => true]);
    }

    /**
     * PUT /servers-accounts/{id}/domains/{domain}/set-as-primary – make the
     * domain the project's main domain (the Engine's main-domain switch).
     */
    public function setAsPrimary(Application $application, string $domain): JsonResponse
    {
        $this->service->setAsPrimaryDomain($application, $domain);

        return response()->json(['success' => true]);
    }

    /**
     * GET /ssl/certificate/installed?domain= – installed cert for the domain.
     */
    public function installedSslCert(Request $request, Application $application): JsonResponse
    {
        // The Admin Area reads this refusal on key 0; the Client Area keys it by its field.
        return response()->json($this->certificates->installedSslCert($application, self::domain(QueryString::from($request, 'domain')), 'domain'));
    }

    /**
     * GET /ssl-offer – the SSL providers the CA can order from. Single-server
     * runs Let's Encrypt itself, so the list is a panel-side constant.
     */
    public function sslOffer(): JsonResponse
    {
        return response()->json(['data' => $this->certificates->sslOffer()]);
    }

    /**
     * 200 when the Engine finished the order in the call, 202 with
     * `pending: true` when it is still validating or issuing: not an error,
     * the open pages hear `ssl-certificate-installed` once it is there.
     */
    public function orderSslCert(SslOrderRequest $request, Application $application): JsonResponse
    {
        $result = $this->certificates->requestSslCert($application, self::domain(Payload::string($request->validated()['domain'] ?? '')));
        if (($result['pending'] ?? false) === true) {
            return response()->json(['success' => true, 'pending' => true], 202);
        }

        return response()->json(['success' => true]);
    }

    /**
     * GET /ssl/certificates/eligibility?domain= – whether a certificate can be
     * ordered for the domain, and why not ({@see SslCertificateService::sslEligibility()}).
     */
    public function sslEligibility(Request $request, Application $application): JsonResponse
    {
        return response()->json(['data' => $this->certificates->sslEligibility($application, self::domain(QueryString::from($request, 'domain')))]);
    }

    public function installSslCert(SslCertificateRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $this->certificates->installSslCert($application, self::domain(Payload::string($params['domain'] ?? '')), $params);

        return response()->json(['success' => true]);
    }

    /**
     * DELETE /ssl/certificates/installed?domain= – drops the certificate and
     * answers the one the domain carries now (the server's own, or the
     * configured issuer's).
     */
    public function removeSslCert(Request $request, Application $application): JsonResponse
    {
        return response()->json($this->certificates->removeSslCert($application, self::domain(QueryString::from($request, 'domain'))));
    }

    /**
     * GET/PUT /ssl/settings/{domain} – the forced-HTTPS toggle.
     */
    public function sslSettings(Request $request, Application $application, string $domain): JsonResponse
    {
        return response()->json($this->certificates->sslSettings($application, $domain, $this->authenticatedUser($request)));
    }

    public function setSslSettings(SslSettingsRequest $request, Application $application, string $domain): JsonResponse
    {
        $force = (bool) $request->validated()['force_https_redirect'];
        $this->service->setSslSettings($application, $domain, $force);

        return response()->json($this->certificates->sslSettings($application, $domain, $this->authenticatedUser($request)));
    }

    public function phpVersion(Application $application, string $domain): JsonResponse
    {
        return response()->json($this->php->phpVersion($application, $domain));
    }

    public function setPhpVersion(PhpVersionRequest $request, Application $application, string $domain): JsonResponse
    {
        $this->php->setPhpVersion($application, $domain, Payload::string($request->validated()['php_version'] ?? ''));

        return response()->json(['success' => true]);
    }

    public function phpVersions(Application $application): JsonResponse
    {
        return response()->json($this->php->phpVersions($application));
    }

    public function phpSettings(Application $application, string $domain): JsonResponse
    {
        return response()->json($this->php->phpSettings($application, $domain));
    }

    public function setPhpSettings(PhpSettingsRequest $request, Application $application, string $domain): JsonResponse
    {
        $this->php->setPhpSettings($application, $domain, $request->settings());

        return response()->json(['success' => true]);
    }

    /**
     * The account's usage, and with it the project's `resources` block (its
     * container limits and the latest usage sample, as the project page has
     * them): the plan usage of My Plans shows the limits the project runs
     * with besides the account's counts.
     */
    public function usage(Application $application, ProjectPresenter $projects): JsonResponse
    {
        return response()->json([...$this->service->usage($application), 'resources' => $projects->resources($application)]);
    }

    /**
     * The domain an SSL call names, refused as a `domain` error when it is missing or could not be one name in the
     * Engine path; the Engine client would otherwise refuse it with its own path message under `path`.
     *
     * @throws ValidationException
     */
    private static function domain(string $domain): string
    {
        if (trim($domain) === '') {
            throw ValidationException::withMessages(['domain' => 'The domain field is required.']);
        }
        if (! EnginePath::isName($domain)) {
            throw ValidationException::withMessages(['domain' => 'The domain is not a valid domain name.']);
        }

        return $domain;
    }
}
