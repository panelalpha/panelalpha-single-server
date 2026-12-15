<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * The install form's values a service's plan decides: the WordPress language
 * and version where the plan does not let the user choose them or the form
 * sent none, and the theme a clean install activates. Community keeps the
 * form's values.
 */
interface WordPressInstallDefaults
{
    /**
     * @param  array{language: string|null, version: string|null, theme: string|null}  $form  the install form's values
     * @return array{language: string|null, version: string|null, theme: string|null}
     */
    public function resolve(HostingService $service, Authenticatable $user, array $form): array;
}
