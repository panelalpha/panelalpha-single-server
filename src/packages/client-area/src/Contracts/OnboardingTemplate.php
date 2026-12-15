<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\TemplateSource;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * The project template a service's WordPress install copies instead of a clean
 * WordPress: a frozen copy, or a template the Engine restores from the template
 * store ({@see \PanelAlpha\ClientArea\Jobs\WordPress\InstallFromTemplateJob}).
 *
 * A plan with its own template always gets it, whatever the form chose; when
 * that template cannot be used the install is refused, never given a clean
 * WordPress instead.
 */
interface OnboardingTemplate
{
    /**
     * The template the install on `$service` uses: its frozen copy (a project
     * on one Engine) or the template in the template store; null for a clean
     * WordPress. `$installType` and `$templateId` are the install form's
     * `install_type` and `instance_template_id`.
     *
     * @throws ValidationException the plan's template, or the chosen one, is not available
     */
    public function forInstall(HostingService $service, ?string $installType, ?int $templateId): Application|TemplateSource|null;
}
