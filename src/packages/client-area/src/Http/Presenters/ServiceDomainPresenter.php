<?php

namespace PanelAlpha\ClientArea\Http\Presenters;

use PanelAlpha\ClientArea\Models\Application;

/**
 * The onboarding domain step's answer: the old
 * `DomainResource` shape `{id, domain}` and the project's `username`, which
 * an API caller names the new project by; never the raw Application model
 * (engine_project_id / engine_payload secrets).
 */
final class ServiceDomainPresenter
{
    /**
     * @return array{id: int, domain: string|null, username: string}
     */
    public function present(Application $application): array
    {
        return [
            'id' => $application->id,
            // The old `www.`-less domain.
            'domain' => $application->presentedDomain(),
            'username' => (string) $application->engine_username,
        ];
    }
}
