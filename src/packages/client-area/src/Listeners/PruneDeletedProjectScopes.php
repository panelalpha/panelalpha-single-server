<?php

namespace PanelAlpha\ClientArea\Listeners;

use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ClientArea\Events\ProjectsUnmirrored;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\MirroredUsernames;

/**
 * A key limited to some projects names them by their Engine username, and a
 * new project can be given the username of a deleted one (the same domain
 * again; on a multi-user panel another user's), and a key limited to the
 * deleted project must not reach the new one. When rows leave
 * the mirror, the usernames that no longer name a project are taken out of
 * every key's limit: a key left with none reaches nothing (an empty limit,
 * never "every project").
 *
 * The REST/MCP keys ({@see UserApiToken}) carry no Engine, so a username is
 * kept while any row has it. A Connect AI token ({@see McpToken}) belongs to
 * one Engine, so only that Engine's rows count; its Engine scope follows in
 * {@see SyncMcpScopes}' job. What the mirror still holds is the mirror's to
 * answer ({@see MirroredUsernames}).
 */
final class PruneDeletedProjectScopes
{
    public function __construct(
        private readonly ApiKeys $keys,
        private readonly MirroredUsernames $mirrored,
    ) {}

    public function handle(ProjectsUnmirrored $event): void
    {
        foreach (UserApiToken::query()->cursor() as $token) {
            $projects = $token->projects;
            if ($projects === null || $projects === []) {
                continue;
            }
            $kept = $this->mirrored->among($projects);
            if (count($kept) !== count($projects)) {
                $this->keys->updateAbilities($token, $this->pruned(...));
            }
        }

        foreach (McpToken::query()->where('engine_id', $event->engineId)->whereNotNull('projects')->cursor() as $token) {
            $projects = Payload::strings($token->projects);
            if ($projects === []) {
                continue;
            }
            $kept = $this->mirrored->among($projects, $event->engineId);
            if (count($kept) !== count($projects)) {
                $token->forceFill(['projects' => $kept])->save();
            }
        }
    }

    /**
     * The abilities without the projects gone from the mirror, read again
     * under the key's lock; a limit lifted meanwhile stays lifted.
     */
    private function pruned(Abilities $abilities): Abilities
    {
        $projects = $abilities->projects();

        return $projects === null ? $abilities : $abilities->withProjects($this->mirrored->among($projects));
    }
}
