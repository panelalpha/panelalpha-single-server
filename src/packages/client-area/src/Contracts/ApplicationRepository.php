<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The only place where application visibility is decided. Controllers never
 * query Application directly; route binding for {application} goes through
 * findForUser(), so an id the user cannot see is a 404 everywhere.
 *
 * Community: every application (one owner). Pro/Multi: applications linked to the user.
 */
interface ApplicationRepository
{
    /**
     * Applications visible to the user, live and staging alike.
     *
     * `$refresh` false reads the local mirror only, for callers that must never
     * block on the Engine (`/home`, `/login`). It never changes ownership
     * filtering; Pro/Multi dispatch the sync job when the Engine was never synced.
     *
     * @return Collection<int, Application>
     */
    public function forUser(Authenticatable $user, bool $refresh = true): Collection;

    /**
     * @throws ModelNotFoundException when the application does not exist or the user cannot see it
     */
    public function findForUser(Authenticatable $user, int $id): Application;

    /**
     * Every mirrored host name (`Application::hostNames()`) of **every** user,
     * for the onboarding "domain taken" check: scoped to the asking user,
     * another user could claim the domain. Not a visibility read; never calls
     * the Engine.
     *
     * @return list<string>
     */
    public function domainsInUse(): array;
}
