<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Who a project belongs to and who it is shared with, as the project payload
 * reports it (old `InstanceResource` `owned`, `owner`, `shared_access`). The
 * share dialog lists `shared_access` (`apis/Instances.js:122`).
 *
 * The single-user default: the user owns every project, shared with nobody.
 */
interface ProjectSharing
{
    /**
     * @return array{owned: bool, owner: array{name: string|null, email: string|null}|null, shared_access: list<array<string, mixed>>}
     */
    public function describe(Application $application, Authenticatable $user): array;
}
