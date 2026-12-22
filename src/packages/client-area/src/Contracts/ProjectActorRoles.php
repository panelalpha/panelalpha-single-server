<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * What the users named in a project's activity are to it, as its Logs tab
 * labels them.
 *
 * The single-user default: whoever acted owns the project.
 */
interface ProjectActorRoles
{
    /** The project's owner; a collaborator has the name of the role it was given. */
    public const string OWNER = 'owner';

    /**
     * @param  list<int>  $userIds
     * @return array<int, string> by user id; a user who is nothing to the project (any more), or whose role the viewer may not see, is left out
     */
    public function rolesOn(Application $application, Authenticatable $viewer, array $userIds): array;
}
