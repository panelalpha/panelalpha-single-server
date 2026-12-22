<?php

namespace PanelAlpha\ClientArea\Access;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Contracts\ProjectActorRoles;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The default {@see ProjectActorRoles}: the one user owns every project.
 */
final class SingleUserActorRoles implements ProjectActorRoles
{
    public function rolesOn(Application $application, Authenticatable $viewer, array $userIds): array
    {
        return array_fill_keys($userIds, self::OWNER);
    }
}
