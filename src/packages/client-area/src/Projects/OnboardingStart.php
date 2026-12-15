<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;

/**
 * An onboarding install that started: the project and the Engine task its
 * install follows (null when the Engine answered none, or when the install was
 * already accepted before).
 */
final readonly class OnboardingStart
{
    public function __construct(
        public Application $application,
        public ?int $taskId,
    ) {}
}
