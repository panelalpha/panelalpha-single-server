<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The onboarding's `shared_access` field: the emails the install, deploy,
 * deploy-key and import requests list (`OnboardingModalWrapper.vue:766`,
 * :1078, :1762, :1935, `OnboardingDeployFromGitModal.vue:349`) get the new
 * project shared with them, as in the old panel.
 *
 * {@see self::assertShareable()} runs before anything is created, so a refusal
 * answers before the project exists; {@see self::share()} once the row exists.
 */
interface OnboardingSharing
{
    /**
     * @param  list<string>  $emails
     *
     * @throws ValidationException an email the owner may not share the project with
     */
    public function assertShareable(Authenticatable $owner, array $emails): void;

    /**
     * @param  list<string>  $emails
     */
    public function share(Authenticatable $owner, Application $application, array $emails): void;
}
