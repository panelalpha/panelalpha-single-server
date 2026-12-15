<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Api\ProxyRulesApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use Throwable;

/**
 * The domains of a project that the web server hands to the project's app: an
 * enabled http proxy rule on port 80 or 443 whose `server_name` is the domain
 * or one of its aliases. Such a domain is answered by the app, so its document
 * root is never served; the Engine stores a new one all the same. The rule is
 * the Engine's own (Engine: core/app/Console/Commands/Domains/DomainsShow.php:52-62).
 */
final class ProxiedDomains
{
    public const string DOCUMENT_ROOT_UNUSED = 'This domain is proxied to the project\'s app on port 80 or 443, so the web server never serves files from its document root. Change the app or its proxy rule instead.';

    /**
     * The proxied server names of the project's Engine, lower-case. A failed
     * read is reported and gives none, so the domain keeps its document root
     * setting.
     *
     * @return array<string, true>
     */
    public function of(Application $application): array
    {
        try {
            // Engine: core/app/Http/Controllers/User/ProxyRuleController.php:50 (index, every project's rules)
            $rules = (new ProxyRulesApi($application->engine()))->all();
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return self::namesFrom($rules);
    }

    /**
     * Refuses a new document root for a proxied domain: the Engine stores it
     * and answers 200, yet no file under it is ever served. The unchanged
     * root an edit dialog sends back with a redirect change passes, and a
     * failed read lets the update through.
     *
     * @throws ValidationException keyed `document_root`
     */
    public function assertDocumentRootServed(Application $application, string $domain, string $documentRoot): void
    {
        $names = $this->of($application);
        if ($names === []) {
            return;
        }

        try {
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            $listed = (new DomainsApi($application->engine()))->domains($application->engineProject());
        } catch (EngineException) {
            return;
        }

        $domain = strtolower(trim($domain));
        foreach ($listed as $row) {
            if (strtolower(trim(Payload::string($row['domain'] ?? null))) !== $domain || ! self::proxies($row, $names)) {
                continue;
            }

            $current = Payload::string(Payload::object($row['details'] ?? null)['document_root'] ?? null);
            if (trim($current, '/') !== trim($documentRoot, '/')) {
                throw ValidationException::withMessages(['document_root' => [self::DOCUMENT_ROOT_UNUSED]]);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rules  the Engine's proxy rules
     * @return array<string, true>
     */
    public static function namesFrom(array $rules): array
    {
        $names = [];
        foreach ($rules as $rule) {
            if (($rule['transport'] ?? null) !== 'http'
                || Payload::bool($rule['enabled'] ?? null) !== true
                || ! in_array(Payload::int($rule['listen_port'] ?? null), ProxyRuleService::WEBSERVER_PORTS, true)) {
                continue;
            }

            $name = strtolower(trim(Payload::string($rule['server_name'] ?? null)));
            if ($name !== '') {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * Whether the domain row (an Engine DomainResource) is proxied.
     *
     * @param  array<string, mixed>  $domain
     * @param  array<string, true>  $names  from {@see of()}
     */
    public static function proxies(array $domain, array $names): bool
    {
        if ($names === []) {
            return false;
        }

        $serverNames = [Payload::string($domain['domain'] ?? null), ...Payload::strings(Payload::object($domain['details'] ?? null)['aliases'] ?? null)];
        foreach ($serverNames as $serverName) {
            if (isset($names[strtolower(trim($serverName))])) {
                return true;
            }
        }

        return false;
    }
}
