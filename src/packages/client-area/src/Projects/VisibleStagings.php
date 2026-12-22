<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The staging copies of a live project that a user sees, as the project
 * list shows them: a collaborator whose share reaches the live project only
 * sees none.
 */
final class VisibleStagings
{
    public function __construct(private readonly ApplicationRepository $applications) {}

    /**
     * @return Collection<int, Application>
     */
    public function of(Application $live, Authenticatable $user): Collection
    {
        $stagings = $live->stagings;
        if ($stagings->isEmpty()) {
            return $stagings;
        }

        $visible = $this->applications->forUser($user, false);

        return $stagings->filter(static fn (Application $staging): bool => $visible->contains($staging))->values();
    }
}
