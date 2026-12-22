<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * The Engine a new project of a service would be made on, for a check that
 * runs there before the project exists. Asking creates and moves nothing.
 */
interface NewProjectEngine
{
    /**
     * @throws ValidationException when no server can take the project
     */
    public function engineIdFor(HostingService $service): int;
}
