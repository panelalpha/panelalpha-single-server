<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Api\ProjectSettingsApi;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * A project's Cloudflare Tunnel: public hostnames in the customer's own
 * Cloudflare zone that reach a project domain through the Engine's
 * `cloudflared` connector, with no inbound port or DNS record pointing at the
 * server. The Engine does the work; the panel keeps nothing of it.
 *
 * Only Cloudflare tunnels are listed and removed here: the PanelAlpha Online
 * tunnels of the same Engine list are the preview's and the free domain's.
 * The token is never answered, not even redacted: only whether one is set.
 */
final class CloudflareTunnelService
{
    public const string PROVIDER = 'cloudflare';

    public const string FOREIGN_DOMAIN = 'The domain is not one of this project\'s domains.';

    public const string TOKEN_SAVED = 'Cloudflare API token saved.';

    /**
     * The project's token state, its Cloudflare tunnels and the domains one can be added to.
     *
     * @return array{token: array{set: bool}, tunnels: list<array<string, mixed>>, domains: list<string>}
     */
    public function state(Application $application): array
    {
        $project = $application->engineProject();
        $setting = (new ProjectSettingsApi($application->engine()))->get($project, ProjectSettingsApi::CLOUDFLARE_API_TOKEN);
        $domains = $this->domains($application);

        $api = new DomainsApi($application->engine());
        $tunnels = [];
        foreach ($domains as $domain) {
            foreach ($api->tunnels($project, $domain) as $tunnel) {
                if (($tunnel['provider'] ?? null) === self::PROVIDER) {
                    $tunnels[] = $this->present($tunnel, $domain);
                }
            }
        }

        return [
            'token' => ['set' => Payload::bool($setting['set'] ?? null) === true],
            'tunnels' => $tunnels,
            'domains' => $domains,
        ];
    }

    /**
     * Store the project's Cloudflare API token. The Engine checks it with
     * Cloudflare first, so a refused one is a 422 on `value`, answered here on
     * `token`.
     *
     * @return array{account_name: string|null}
     */
    public function setToken(Application $application, string $token): array
    {
        try {
            $answer = (new ProjectSettingsApi($application->engine()))
                ->set($application->engineProject(), ProjectSettingsApi::CLOUDFLARE_API_TOKEN, $token);
        } catch (EngineValidationException $e) {
            $refusal = EngineErrors::validation($e);
            $errors = $refusal->errors();
            throw ValidationException::withMessages(['token' => Payload::strings($errors['value'] ?? null) ?: [$refusal->getMessage()]]);
        }

        return ['account_name' => Payload::nullableString($answer['account_name'] ?? null)];
    }

    /**
     * Remove the token. The Engine refuses while Cloudflare tunnels run on it
     * unless `$force`, which removes them first.
     */
    public function clearToken(Application $application, bool $force): void
    {
        (new ProjectSettingsApi($application->engine()))
            ->clear($application->engineProject(), ProjectSettingsApi::CLOUDFLARE_API_TOKEN, $force);
    }

    /**
     * Put `$hostname` (in a zone the token controls) in front of one of the
     * project's domains.
     *
     * @return array<string, mixed>
     */
    public function create(Application $application, string $domain, string $hostname): array
    {
        $domain = strtolower($domain);
        if (! in_array($domain, $this->domains($application), true)) {
            throw ValidationException::withMessages(['domain' => [self::FOREIGN_DOMAIN]]);
        }

        $tunnel = (new DomainsApi($application->engine()))
            ->createTunnel($application->engineProject(), $domain, strtolower($hostname), self::PROVIDER);

        return $this->present($tunnel, $domain);
    }

    /**
     * Remove one Cloudflare tunnel hostname, from whichever project domain it
     * is in front of. A hostname that is no Cloudflare tunnel of the project
     * is a 404, so a preview tunnel cannot be taken down here.
     */
    public function delete(Application $application, string $hostname): void
    {
        $hostname = strtolower($hostname);
        $project = $application->engineProject();
        $api = new DomainsApi($application->engine());
        foreach ($this->domains($application) as $domain) {
            foreach ($api->tunnels($project, $domain) as $tunnel) {
                if (($tunnel['provider'] ?? null) === self::PROVIDER && strtolower(Payload::string($tunnel['hostname'] ?? null)) === $hostname) {
                    $api->deleteTunnel($project, $domain, $hostname);

                    return;
                }
            }
        }

        abort(404);
    }

    /**
     * The project's domain names (main, addon and subdomains).
     *
     * @return list<string>
     */
    private function domains(Application $application): array
    {
        $names = [];
        foreach ((new DomainsApi($application->engine()))->domains($application->engineProject()) as $domain) {
            $name = strtolower(Payload::string($domain['domain'] ?? null));
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $tunnel  Engine TunnelResource
     * @return array<string, mixed>
     */
    private function present(array $tunnel, string $domain): array
    {
        $details = Payload::object($tunnel['details'] ?? null);

        return [
            'hostname' => Payload::string($tunnel['hostname'] ?? null),
            'domain' => Payload::nullableString($tunnel['domain'] ?? null) ?? $domain,
            'url' => Payload::nullableString($tunnel['url'] ?? null),
            // The CNAME the Engine keeps in the zone; without it the name does not resolve yet.
            'dns_record' => Payload::nullableString($details['cloudflare_dns_record_id'] ?? null) !== null,
            'created_at' => Payload::nullableString($tunnel['created_at'] ?? null),
        ];
    }
}
