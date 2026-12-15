<?php

namespace PanelAlpha\ClientArea\Http\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * The `{service}` of a hosting route: one of the signed-in user's services,
 * or 404 (Community has only the virtual service).
 */
trait ResolvesUserService
{
    abstract protected function authenticatedUser(Request $request): Authenticatable;

    protected function userService(Request $request, int $service): HostingService
    {
        $hostingService = app(ServiceDirectory::class)->findForUser($this->authenticatedUser($request), $service);
        abort_if($hostingService === null, 404);

        return $hostingService;
    }
}
