<?php

namespace PanelAlpha\ClientArea\Hosting;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * The project's own Engine domains: the one the Client Area sent back, and
 * every name they answer for.
 */
final class ProjectDomains
{
    /**
     * The project's own domain row from `GET domains`, or null. The CA sends
     * the domain back as shown, without `www.`: an exact name wins, otherwise
     * the presented main domain matches the mirrored one. Names compare
     * without case, as the Engine's install and order routes do.
     *
     * @return array<string, mixed>|null
     */
    public function find(Application $application, string $domain): ?array
    {
        $domains = (new DomainsApi($application->engine()))->domains($application->engineProject());

        foreach ([$domain, $application->engineDomainName($domain)] as $name) {
            foreach ($domains as $candidate) {
                if (is_string($candidate['domain'] ?? null) && strcasecmp($candidate['domain'], $name) === 0) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Keep the names the project answers for (its domains and their aliases)
     * as its Engine lists them after a domain was added, changed or removed,
     * so the panel-wide "in use" check sees the change before the next sync
     * ({@see Application::hostNames()}). A listing that fails leaves them to
     * that sync.
     */
    public function recordHostNames(Application $application): void
    {
        try {
            $listed = (new DomainsApi($application->engine()))->domains($application->engineProject());
        } catch (EngineException|EngineValidationException) {
            return;
        }

        $payload = is_array($application->engine_payload) ? $application->engine_payload : [];
        $payload['domain_names'] = self::hostNames($listed);
        $application->engine_payload = $payload;
        $application->save();
    }

    /**
     * @param  list<array<string, mixed>>  $listed
     * @return list<string>
     */
    private static function hostNames(array $listed): array
    {
        $names = [];
        foreach ($listed as $row) {
            $aliases = Payload::strings(Payload::object($row['details'] ?? null)['aliases'] ?? null);
            foreach ([Payload::string($row['domain'] ?? null), ...$aliases] as $name) {
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }
}
