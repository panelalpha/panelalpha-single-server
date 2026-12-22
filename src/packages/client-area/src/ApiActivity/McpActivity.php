<?php

namespace PanelAlpha\ClientArea\ApiActivity;

use Illuminate\Database\Eloquent\Builder;
use PanelAlpha\ApiLogs\ActivityPage;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * A user's MCP tool calls from the panel's own log, newest first
 * ({@see McpActivityRecorder}), for every token `/api/mcp-tokens` lists:
 * Engine MCP tokens and older OAuth connections (`mcp_tokens` rows) and MCP
 * keys (`user_token`, `user_api_tokens` rows).
 *
 * A token is named by the id `/api/mcp-tokens` lists it with: an Engine token
 * by its Engine token id on `engine_id`, deleted ones included; without
 * `engine_id`, a key by its own id, deleted ones included. Any other id
 * matches nothing.
 */
final class McpActivity
{
    /** The token types of an Engine MCP token's row. */
    private const array ENGINE_TOKEN_TYPES = [ApiActivityLog::TOKEN_MCP, ApiActivityLog::TOKEN_OAUTH];

    /**
     * @param  list<int>|null  $tokenIds  null: every token of the user
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    public function page(PanelUser $user, ?array $tokenIds, ?string $tokenType, int $page, ?int $engineId = null): array
    {
        $keyIds = $tokenIds === null || $engineId !== null ? [] : $this->keyIds($user, $tokenIds);
        $engineTokenIds = $tokenIds === null ? null : array_values(array_diff($tokenIds, $keyIds));

        $query = ApiActivityLog::query()
            ->where('kind', ApiActivityLog::KIND_MCP)
            ->where('user_id', $user->getAuthIdentifier())
            ->where(function (Builder $query) use ($engineTokenIds, $keyIds, $tokenIds, $user, $engineId): void {
                $query->where(function (Builder $engine) use ($engineTokenIds, $user, $engineId): void {
                    $engine->whereIn('token_type', self::ENGINE_TOKEN_TYPES);
                    if ($engineTokenIds !== null) {
                        $engine->whereIn('token_id', $this->rowIds($user, $engineTokenIds, $engineId));
                    }
                })->orWhere(static function (Builder $key) use ($keyIds, $tokenIds): void {
                    // Deleted keys too: their calls stay in the log, as a deleted Engine
                    // token's do. `kind` and `user_id` above keep these rows to the user's
                    // MCP keys.
                    $key->where('token_type', ApiActivityLog::TOKEN_USER);
                    if ($tokenIds !== null) {
                        $key->whereIn('token_id', $keyIds);
                    }
                });
            });
        if ($tokenType !== null) {
            $query->where('token_type', $tokenType);
        }

        $paginator = $query->orderByDesc('id')->paginate(ApiActivityLog::PER_PAGE, ['*'], 'page', $page);
        $listed = $this->listedIds(array_values(array_map(
            static fn (ApiActivityLog $row): ?int => $row->token_type === ApiActivityLog::TOKEN_USER ? null : $row->token_id,
            $paginator->items(),
        )));

        return ActivityPage::of($paginator, static fn (ApiActivityLog $row): array => [
            'id' => $row->id,
            'token_id' => $row->token_id === null ? null : ($row->token_type === ApiActivityLog::TOKEN_USER ? $row->token_id : ($listed[$row->token_id] ?? null)),
            'token_type' => $row->token_type,
            'token_name' => $row->token_name,
            'engine_id' => $row->engine_id,
            'project' => $row->project,
            'tool' => $row->action,
            'status' => $row->status,
            'error_message' => $row->error_message,
            'duration_ms' => $row->duration_ms,
            'created_at' => $row->created_at?->toJSON(),
        ]);
    }

    /**
     * Those of the ids that are MCP keys of the user: the keys that exist and
     * the deleted ones, whose calls stay in the log under their own id.
     *
     * @param  list<int>  $tokenIds
     * @return list<int>
     */
    private function keyIds(PanelUser $user, array $tokenIds): array
    {
        $existing = UserApiToken::query()
            ->ofUser($user->getAuthIdentifier())
            ->ofKind(UserApiKind::MCP)
            ->whereIn('id', $tokenIds)
            ->pluck('id')
            ->all();
        $logged = ApiActivityLog::query()
            ->where('kind', ApiActivityLog::KIND_MCP)
            ->where('user_id', $user->getAuthIdentifier())
            ->where('token_type', ApiActivityLog::TOKEN_USER)
            ->whereIn('token_id', $tokenIds)
            ->distinct()
            ->pluck('token_id')
            ->all();

        return array_values(array_unique(Payload::ints([...$existing, ...$logged])));
    }

    /**
     * @param  list<int>  $tokenIds
     * @return list<int>
     */
    private function rowIds(PanelUser $user, array $tokenIds, ?int $engineId): array
    {
        return Payload::ints(McpToken::withTrashed()
            ->where('user_id', $user->getAuthIdentifier())
            ->when($engineId !== null, static fn ($query) => $query->where('engine_id', $engineId))
            ->whereIn('engine_token_id', $tokenIds)
            ->pluck('id')
            ->all());
    }

    /**
     * @param  list<int|null>  $rowIds
     * @return array<int, int> row id => the id `/api/mcp-tokens` lists
     */
    private function listedIds(array $rowIds): array
    {
        $rowIds = array_values(array_unique(array_filter($rowIds, static fn (?int $id): bool => $id !== null)));
        if ($rowIds === []) {
            return [];
        }

        $listed = [];
        foreach (McpToken::withTrashed()->whereKey($rowIds)->get(['id', 'engine_token_id']) as $row) {
            $listed[$row->id] = $row->engine_token_id;
        }

        return $listed;
    }
}
