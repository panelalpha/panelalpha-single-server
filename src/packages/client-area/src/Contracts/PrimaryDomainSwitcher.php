<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Make an addon domain the project's primary domain. The default is
 * {@see \PanelAlpha\ClientArea\Hosting\EnginePrimaryDomainSwitch}.
 */
interface PrimaryDomainSwitcher
{
    /**
     * @throws ValidationException
     */
    public function switch(Application $application, string $domain): void;
}
