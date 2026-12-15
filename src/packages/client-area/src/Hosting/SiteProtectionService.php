<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Api\SiteProtectionApi;
use PanelAlpha\EngineClient\EngineFeatures;

/**
 * A project's site protection, every edition: the site password the host
 * proxy asks for before any page of the project, and IP rules that let in or
 * keep out addresses and ranges. The Engine stores and enforces both; the
 * panel keeps nothing and never answers the password.
 *
 * What an older Engine cannot do is refused before it is asked: a username
 * (it accepts any) and IP rules (it has none).
 */
final class SiteProtectionService
{
    public const string USERNAME_UNSUPPORTED = 'This server cannot require a username yet: leave it empty, any username is then accepted. Updating the server\'s Engine adds it.';

    public const string IP_ACCESS_UNSUPPORTED = 'This server cannot restrict a site by IP address yet. Updating the server\'s Engine adds it.';

    /**
     * @return array{password: array{enabled: bool, username: string|null, username_supported: bool}, ip_access: array{supported: bool, enforced: bool|null, rules: list<array<string, mixed>>}}
     */
    public function state(Application $application): array
    {
        $project = $application->engineProject();
        $api = new SiteProtectionApi($application->engine());
        $details = Payload::object((new ProjectsApi($application->engine()))->show($project)['details'] ?? null);

        $ipAccess = ['supported' => false, 'enforced' => null, 'rules' => []];
        if (EngineFeatures::supports($application->engine(), EngineFeatures::SITE_IP_ACCESS)) {
            $answer = $api->ipAccess($project);
            $ipAccess = [
                'supported' => true,
                'enforced' => Payload::bool($answer['enforced'] ?? null),
                'rules' => array_map(self::rule(...), Payload::objects($answer['rules'] ?? null)),
            ];
        }

        return [
            'password' => [
                'enabled' => Payload::bool($details['password_protection'] ?? null) === true,
                'username' => Payload::nullableString($details['password_protection_username'] ?? null),
                'username_supported' => EngineFeatures::supports($application->engine(), EngineFeatures::SITE_PASSWORD_USERNAME),
            ],
            'ip_access' => $ipAccess,
        ];
    }

    public function setPassword(Application $application, string $password, ?string $username): void
    {
        $api = new SiteProtectionApi($application->engine());
        if ($username !== null && ! EngineFeatures::supports($application->engine(), EngineFeatures::SITE_PASSWORD_USERNAME)) {
            throw ValidationException::withMessages(['username' => [self::USERNAME_UNSUPPORTED]]);
        }

        $api->setPassword($application->engineProject(), $password, $username);
    }

    public function removePassword(Application $application): void
    {
        (new SiteProtectionApi($application->engine()))->removePassword($application->engineProject());
    }

    /**
     * @return array<string, mixed> the rule
     */
    public function addRule(Application $application, string $action, string $address, ?string $note): array
    {
        $api = new SiteProtectionApi($application->engine());
        if (! EngineFeatures::supports($application->engine(), EngineFeatures::SITE_IP_ACCESS)) {
            throw ValidationException::withMessages(['address' => [self::IP_ACCESS_UNSUPPORTED]]);
        }

        return self::rule($api->addIpRule($application->engineProject(), $action, $address, $note));
    }

    public function deleteRule(Application $application, string $ruleId): void
    {
        $api = new SiteProtectionApi($application->engine());
        if (! EngineFeatures::supports($application->engine(), EngineFeatures::SITE_IP_ACCESS)) {
            abort(404);
        }

        $api->deleteIpRule($application->engineProject(), $ruleId);
    }

    /**
     * @param  array<string, mixed>  $rule  the Engine's rule
     * @return array{id: string, action: string, address: string, note: string|null, created_at: string|null}
     */
    private static function rule(array $rule): array
    {
        return [
            'id' => Payload::string($rule['id'] ?? null),
            'action' => Payload::string($rule['action'] ?? null),
            'address' => Payload::string($rule['address'] ?? null),
            'note' => Payload::nullableString($rule['note'] ?? null),
            'created_at' => Payload::nullableString($rule['created_at'] ?? null),
        ];
    }
}
