<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\OnboardingTemplate;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\TemplateSource;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * Community's answer: no project templates, so the onboarding always installs
 * a clean WordPress (its onboarding is the simple one, which never reads the
 * form's install type).
 */
final class NoOnboardingTemplate implements OnboardingTemplate
{
    public function forInstall(HostingService $service, ?string $installType, ?int $templateId): Application|TemplateSource|null
    {
        return null;
    }
}
