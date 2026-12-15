<?php

namespace PanelAlpha\ClientArea\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Contracts\WordPressInstallDefaults;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * Community's install defaults: no plan, so the form's values stand.
 */
final class FormWordPressInstallDefaults implements WordPressInstallDefaults
{
    public function resolve(HostingService $service, Authenticatable $user, array $form): array
    {
        return $form;
    }
}
