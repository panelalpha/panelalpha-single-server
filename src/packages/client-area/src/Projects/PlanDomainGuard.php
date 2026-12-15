<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ExistingDnsZones;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * The plan's domain and subdomain blacklists ({@see ServiceOnboarding::allowsDomain()})
 * on every way a name gets onto a project, so no route skips the admin's
 * restriction. Community blocks nothing.
 */
final class PlanDomainGuard
{
    public function __construct(
        private readonly ServiceOnboarding $onboarding,
        private readonly ServiceDirectory $services,
        private readonly ExistingDnsZones $zones,
    ) {}

    /**
     * @throws ValidationException keyed `$field` with the onboarding's text
     */
    public function assertAllows(HostingService $service, string $domain, string $field = 'domain'): void
    {
        $name = strtolower(trim($domain));
        if (str_starts_with($name, 'www.')) {
            $name = substr($name, 4);
        }
        if ($name !== '' && ! $this->onboarding->allowsDomain($service, $name)) {
            throw ValidationException::withMessages([$field => [OnboardingDomainStep::NOT_AVAILABLE]]);
        }
    }

    /**
     * A domain whose own DNS zone the service's DNS server already has for
     * someone else ({@see ExistingDnsZones}): refused before the Engine adds
     * the domain, as that zone would keep answering for it.
     *
     * @throws ValidationException keyed `$field` with the refusal
     */
    public function assertZoneFree(HostingService $service, string $domain, string $field = 'domain'): void
    {
        $name = strtolower(trim($domain));
        $refusal = $name === '' ? null : $this->zones->refusal($service, $name);
        if ($refusal !== null) {
            throw ValidationException::withMessages([$field => [$refusal]]);
        }
    }

    /**
     * The zone check for a project's own service.
     *
     * @throws ValidationException
     */
    public function assertProjectZoneFree(Application $application, string $domain, string $field = 'domain'): void
    {
        $this->assertZoneFree($this->services->ofApplication($application), $domain, $field);
    }

    /**
     * The same check for a project's own service.
     *
     * @param  list<string>  $domains
     *
     * @throws ValidationException
     */
    public function assertProjectAllows(Application $application, array $domains, string $field = 'domain'): void
    {
        $service = $this->services->ofApplication($application);
        foreach ($domains as $domain) {
            $this->assertAllows($service, $domain, $field);
        }

        // The Engine's shared base domain is no plan's to give: on every plan,
        // a project holding it takes every other project's free name
        // ({@see DomainValidation::assertNotPlatformBase()}).
        $validation = app(DomainValidation::class);
        foreach ($domains as $domain) {
            $validation->assertNotPlatformBase($application, $domain, $field);
        }
    }
}
