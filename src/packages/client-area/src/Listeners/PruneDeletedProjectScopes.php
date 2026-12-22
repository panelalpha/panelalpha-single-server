<?php

namespace PanelAlpha\ClientArea\Listeners;

use Illuminate\Database\Eloquent\Model;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Events\ProjectsUnmirrored;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\MirroredUsernames;
use Throwable;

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
 * kept while a project its owner reaches has it ({@see McpProjectScope}):
 * another user's project of that name, on another server, keeps nothing in
 * the key. The Engine has deleted the project by now, so a key that cannot be
 * saved (a locked database) is tried again and then left to the next prune,
 * never failing the delete; a Connect AI token too. A Connect AI token ({@see McpToken}) belongs to
 * one Engine, so only that Engine's rows count; its Engine scope follows in
 * {@see SyncMcpScopes}' job. What the mirror still holds is the mirror's to
 * answer ({@see MirroredUsernames}).
 */
final class PruneDeletedProjectScopes
{
    /** Tries to save one key's pruned limit. */
    private const int SAVE_ATTEMPTS = 3;

    /** Milliseconds between two tries. */
    private const int SAVE_RETRY_MS = 200;

    public function __construct(
        private readonly ApiKeys $keys,
        private readonly MirroredUsernames $mirrored,
        private readonly McpProjectScope $scope,
    ) {}

    public function handle(ProjectsUnmirrored $event): void
    {
        $this->pruneKeys();
        $this->pruneConnectAiTokens($event->engineId);
    }

    private function pruneKeys(): void
    {
        /** @var array<int, list<string>> $reached */
        $reached = [];
        foreach (UserApiToken::query()->cursor() as $token) {
            $projects = $token->projects;
            if ($projects === null || $projects === []) {
                continue;
            }
            $usernames = $reached[$token->user_id] ??= $this->usernamesReachedBy($token->user_id);
            if (array_diff($projects, $usernames) !== []) {
                $this->pruneKey($token, $usernames);
            }
        }
    }

    /**
     * Take out of the key's limit, read again under the key's lock, every
     * username its owner no longer reaches; a limit lifted meanwhile stays lifted.
     *
     * @param  list<string>  $usernames
     */
    private function pruneKey(UserApiToken $token, array $usernames): void
    {
        $prune = static function (Abilities $abilities) use ($usernames): Abilities {
            $projects = $abilities->projects();

            return $projects === null ? $abilities : $abilities->withProjects(array_values(array_intersect($projects, $usernames)));
        };

        self::tryToSave(fn () => $this->keys->updateAbilities($token, $prune));
    }

    /**
     * Save a pruned limit, tried again a few times; one that still fails is
     * reported and left to the next prune.
     */
    private static function tryToSave(callable $save): void
    {
        try {
            retry(self::SAVE_ATTEMPTS, $save, self::SAVE_RETRY_MS);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return list<string>
     */
    private function usernamesReachedBy(int $userId): array
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');
        $user = $model::query()->find($userId);
        if (! $user instanceof PanelUser) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (Application $application): string => (string) $application->engine_username,
            $this->scope->reachable($user),
        )));
    }

    private function pruneConnectAiTokens(int $engineId): void
    {
        foreach (McpToken::query()->where('engine_id', $engineId)->whereNotNull('projects')->cursor() as $token) {
            $projects = Payload::strings($token->projects);
            if ($projects === []) {
                continue;
            }
            $kept = $this->mirrored->among($projects, $engineId);
            if (count($kept) !== count($projects)) {
                self::tryToSave(static fn () => $token->forceFill(['projects' => $kept])->save());
            }
        }
    }
}
