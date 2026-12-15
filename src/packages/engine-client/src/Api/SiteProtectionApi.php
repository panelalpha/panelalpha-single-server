<?php

namespace PanelAlpha\EngineClient\Api;

use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * A project's site protection on the Engine: the site password the host proxy
 * asks for before any page of the project (`PUT|DELETE /projects/{u}/password`,
 * its state in the project resource's `details.password_protection` and
 * `details.password_protection_username`), and the IP allow/deny rules of
 * `/projects/{u}/ip-access` ({@see EngineFeatures::SITE_IP_ACCESS}). Only an
 * Engine whose webserver is nginx-proxy enforces either (`enforced`).
 *
 * Engine: core/app/Http/Controllers/User/ProjectPasswordController.php,
 * core/app/System/Project/SitePasswordProtection.php.
 */
final class SiteProtectionApi
{
    public function __construct(readonly EngineClient $engine) {}

    /**
     * Set or replace the site password. A `$username` is sent only to an
     * Engine that honours it ({@see EngineFeatures::SITE_PASSWORD_USERNAME}); without one any
     * username is accepted and only the password counts.
     *
     * @return array<string, mixed> the project resource
     */
    public function setPassword(EngineProject $project, string $password, ?string $username = null): array
    {
        $body = ['password' => $password];
        if ($username !== null && EngineFeatures::supports($this->engine, EngineFeatures::SITE_PASSWORD_USERNAME)) {
            $body['site_username'] = $username;
        }

        return Payload::object($this->engine->put($project->enginePath('password'), $body)->json('data'));
    }

    /**
     * Remove the site password; the stored one is not kept.
     *
     * @return array<string, mixed> the project resource
     */
    public function removePassword(EngineProject $project): array
    {
        return Payload::object($this->engine->delete($project->enginePath('password'))->json('data'));
    }

    /**
     * `{rules: [{id, action, address, note, created_at}], enforced}`.
     *
     * @return array<string, mixed>
     */
    public function ipAccess(EngineProject $project): array
    {
        return Payload::object($this->engine->get($project->enginePath('ip-access'))->json('data'));
    }

    /**
     * Add one rule: `action` allow|deny, `address` an IPv4/IPv6 address or
     * CIDR range, `note` optional. A refused address is a 422 on `address`.
     *
     * @return array<string, mixed> the rule
     */
    public function addIpRule(EngineProject $project, string $action, string $address, ?string $note = null): array
    {
        return Payload::object($this->engine->post($project->enginePath('ip-access/rules'), array_filter([
            'action' => $action,
            'address' => $address,
            'note' => $note,
        ], static fn ($value): bool => $value !== null))->json('data'));
    }

    /**
     * Remove one rule; an unknown id is the Engine's 404.
     */
    public function deleteIpRule(EngineProject $project, string $ruleId): void
    {
        $this->engine->delete($project->enginePath('ip-access/rules/'.rawurlencode($ruleId)));
    }
}
