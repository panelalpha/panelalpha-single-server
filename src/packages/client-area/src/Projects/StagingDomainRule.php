<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceDnsEmail;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * The domain a staging copy may be given: one the Engine can serve and one
 * the plan's staging-domain rule (`domain_for_staging`) allows.
 */
final class StagingDomainRule
{
    private const string LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    /**
     * @throws ValidationException keyed `domain`
     */
    public function assertAllowed(Application $parent, string $domain): void
    {
        $this->assertDomainCanBeServed($domain);
        $this->assertPlanAllowsDomain($parent, $domain);
    }

    /**
     * Without a domain the Engine names the copy below the site's own domain,
     * which a plan with a fixed staging domain does not allow. A fixed domain
     * in the PanelAlpha Online zone is the exception: only the Engine can
     * register a name there.
     *
     * @throws ValidationException keyed `domain`
     */
    public function assertMayBeLeftOut(Application $parent): void
    {
        $service = app(ServiceDirectory::class)->ofApplication($parent);
        if ($service->stagingDomainType !== 'fixed_subdomain') {
            return;
        }
        $base = self::base($parent, $service);
        if ($base === '' || StagingService::inOnlineZone($base)) {
            return;
        }

        throw ValidationException::withMessages(['domain' => [sprintf(StagingService::STAGING_DOMAIN_REQUIRED, $base)]]);
    }

    /**
     * @throws ValidationException
     */
    private function assertDomainCanBeServed(string $domain): void
    {
        if (StagingService::inOnlineZone($domain)) {
            throw ValidationException::withMessages(['domain' => [StagingService::ONLINE_DOMAIN_REFUSED]]);
        }
    }

    /**
     * The plan's staging-domain rule, as the staging dialog builds the name
     * (CA: src/entities/project/create-staging.ts:66-102):
     * `subdomain_of_site_domain` a name below the site's domain,
     * `fixed_subdomain` one below the plan's fixed domain, `any_domain` any
     * name. With nested-subdomain conversion the dialog joins the label to a
     * domain that is itself a subdomain with `-` (`staging-shop.acme.com`).
     * The API is held to the same rule.
     *
     * @throws ValidationException
     */
    private function assertPlanAllowsDomain(Application $parent, string $domain): void
    {
        $service = app(ServiceDirectory::class)->ofApplication($parent);
        if ($service->stagingDomainType === 'any_domain') {
            return;
        }
        $base = self::base($parent, $service);
        if ($base === '' || $this->isBelow(strtolower(rtrim(trim($domain), '.')), $base, $parent, $service)) {
            return;
        }

        throw ValidationException::withMessages(['domain' => [sprintf(StagingService::STAGING_DOMAIN_REFUSED, $base)]]);
    }

    /**
     * The domain a staging name must sit below; empty when there is nothing to
     * hold the name to (no fixed domain set on the plan).
     */
    private static function base(Application $parent, HostingService $service): string
    {
        $base = $service->stagingDomainType === 'fixed_subdomain' ? $service->stagingFixedDomain : (string) $parent->domain;

        return strtolower(trim($base, " \t\n\r\0\x0B."));
    }

    private function isBelow(string $name, string $base, Application $parent, HostingService $service): bool
    {
        $quoted = preg_quote($base, '/');
        if (preg_match('/^(?:'.self::LABEL.'\.)+'.$quoted.'$/', $name) === 1) {
            return true;
        }

        return substr_count($base, '.') >= 2
            && preg_match('/^'.self::LABEL.'-'.$quoted.'$/', $name) === 1
            && app(ServiceDnsEmail::class)->projectFields($parent, $service)['convert_nested_subdomains_for_staging'];
    }
}
