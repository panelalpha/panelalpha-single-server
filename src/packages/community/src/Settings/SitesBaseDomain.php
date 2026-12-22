<?php

namespace PanelAlpha\Community\Settings;

use PanelAlpha\ClientArea\Contracts\EngineSystemInfoCache;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * The domain the Engine names a project created without a domain of its own
 * under (`<project>.<domain>`), and where such a project lands without it.
 */
final class SitesBaseDomain
{
    public function __construct(
        private readonly EngineResolver $engines,
        private readonly EngineSystemInfoCache $systemInfo,
    ) {}

    /**
     * `project_domain_bases` is the Engine's naming ladder for a project
     * created with neither a domain nor a tunnel, best first (Engine
     * `DomainPlan::bases()`); null from an Engine that does not report it.
     *
     * @return array{sites_base_domain: ?string, project_domain_bases: list<array{base: string, source: string, suffixed: bool, publicly_resolvable: ?bool}>|null, certificate_issuer: ?string, shared_zone_issuance: bool, panelalpha_online_error: ?string}
     */
    public function describe(): array
    {
        $info = $this->system()->info();
        $domain = Payload::nullableString($info['sites_base_domain'] ?? null);
        $certificates = Payload::object($info['sites_certificates'] ?? null);
        $onlineError = Payload::object(Payload::object($info['panelalpha_online'] ?? null)['last_error'] ?? null);

        return [
            'sites_base_domain' => $domain !== '' ? $domain : null,
            'project_domain_bases' => self::bases($info['project_domain_bases'] ?? null),
            'certificate_issuer' => Payload::nullableString($certificates['issuer'] ?? null),
            'shared_zone_issuance' => Payload::bool($certificates['shared_zone_issuance'] ?? null) ?? false,
            'panelalpha_online_error' => Payload::nullableString($onlineError['message'] ?? null),
        ];
    }

    /**
     * An empty value clears it; the Engine refuses a name that cannot hold a
     * public certificate with its 422 on `sites_base_domain`. The free
     * subdomain bases `/home` offers follow at once.
     */
    public function save(mixed $domain): void
    {
        $this->system()->updateSslConfig([
            'sites_base_domain' => trim(Payload::string($domain)),
        ]);
        $this->systemInfo->refreshNow();
    }

    /**
     * @return list<array{base: string, source: string, suffixed: bool, publicly_resolvable: ?bool}>|null
     */
    private static function bases(mixed $reported): ?array
    {
        if (! is_array($reported)) {
            return null;
        }

        $bases = [];
        foreach (Payload::objects($reported) as $base) {
            $name = Payload::string($base['base'] ?? null);
            if ($name !== '') {
                $bases[] = [
                    'base' => $name,
                    'source' => Payload::string($base['source'] ?? null),
                    'suffixed' => Payload::bool($base['suffixed'] ?? null) ?? false,
                    'publicly_resolvable' => Payload::bool($base['publicly_resolvable'] ?? null),
                ];
            }
        }

        return $bases;
    }

    private function system(): SystemApi
    {
        return new SystemApi($this->engines->forEngine($this->engines->defaultEngineId()));
    }
}
