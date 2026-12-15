<?php

namespace PanelAlpha\ClientArea\Sync;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Which Engine usernames the `applications` mirror still holds, for every
 * user: a read of the mirror itself, as the sync's, not a visibility read
 * ({@see \PanelAlpha\ClientArea\Contracts\ApplicationRepository} answers
 * "which projects can this user see"). The key scope pruning
 * ({@see \PanelAlpha\ClientArea\Listeners\PruneDeletedProjectScopes}) asks it
 * once rows left the mirror.
 */
final class MirroredUsernames
{
    /**
     * The usernames of the list that still name a project row (of the Engine,
     * when given), in the list's order.
     *
     * @param  list<string>  $usernames
     * @return list<string>
     */
    public function among(array $usernames, ?int $engineId = null): array
    {
        if ($usernames === []) {
            return [];
        }

        $query = Application::query()->whereIn('engine_username', $usernames);
        if ($engineId !== null) {
            $query->where('engine_id', $engineId);
        }
        $found = Payload::strings($query->pluck('engine_username')->all());

        return array_values(array_filter($usernames, static fn (string $username): bool => in_array($username, $found, true)));
    }
}
