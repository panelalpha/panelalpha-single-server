<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Http\Request;
use PanelAlpha\ApiLogs\ActivityPage;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ApiLogs\ApiActivityRecorder;
use PanelAlpha\ClientArea\ApiActivity\McpActivityRecorder;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Models\UserApiToken;

/**
 * The panel's log of what a user's API tokens did ({@see ApiActivityLog},
 * `token_type` {@see ApiActivityLog::TOKEN_USER}): the server (`engine_id`;
 * 0 for a call the panel answered across servers), the project, the
 * operation, the method and path without the query string, the status and
 * how long it took. Never a header, the bearer, a body or the query string.
 *
 * An MCP row is one `tools/call` through `<panel>/mcp`: the tool is the
 * operation, the path `/mcp`, and the status `success` or `error` with the
 * tool's message, as the Connect AI rows store it
 * ({@see \PanelAlpha\ClientArea\ApiActivity\McpActivityRecorder}). Never the
 * arguments.
 */
final class UserApiActivity
{
    public function __construct(private readonly ApiActivityRecorder $recorder) {}

    /**
     * Best effort ({@see ApiActivityRecorder}): a failed write is reported
     * and never breaks the answer.
     */
    public function recordRest(Request $request, UserApiToken $token, int $engineId, ?string $project, ?string $operation, string $path, int $status, int $durationMs, ?string $error = null): void
    {
        $this->recorder->record([
            'kind' => ApiActivityLog::KIND_REST,
            'token_type' => ApiActivityLog::TOKEN_USER,
            'token_id' => $token->id,
            'token_name' => $token->name,
            'user_id' => $token->user_id,
            'engine_id' => $engineId,
            'project' => $project,
            'action' => $operation,
            'method' => $request->getMethod(),
            'path' => '/'.ltrim($path, '/'),
            'status' => (string) $status,
            'duration_ms' => $durationMs,
            'ip' => $request->ip(),
            'error_message' => $error,
        ]);
    }

    /**
     * Best effort, as {@see recordRest()}.
     */
    public function recordMcp(Request $request, UserApiToken $token, int $engineId, ?string $project, ?string $tool, ?string $error, bool $failed, int $durationMs): void
    {
        $this->recorder->record([
            'kind' => ApiActivityLog::KIND_MCP,
            'token_type' => ApiActivityLog::TOKEN_USER,
            'token_id' => $token->id,
            'token_name' => $token->name,
            'user_id' => $token->user_id,
            'engine_id' => $engineId,
            'project' => $project,
            'action' => $tool,
            'method' => 'POST',
            'path' => '/mcp',
            'status' => $failed ? 'error' : 'success',
            'error_message' => $failed ? $error : null,
            'duration_ms' => $durationMs,
            'ip' => $request->ip(),
        ]);
    }

    /**
     * A call refused before it reached a tool (a revoked or expired key, the
     * rate limit), named by the tool or JSON-RPC method it asked for.
     */
    public function recordMcpRefusal(Request $request, UserApiToken $token, string $error): void
    {
        $this->recordMcp($request, $token, 0, null, McpActivityRecorder::refusedAction($request), $error, true, 0);
    }

    /**
     * The user's calls with their own tokens, newest first: of one kind (null:
     * both), of some of the tokens (null: every one; ids of `user_api_tokens`).
     *
     * @param  list<int>|null  $tokenIds
     * @param  int|null  $perPage  null: {@see ApiActivityLog::PER_PAGE}
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    public function page(PanelUser $user, ?string $kind, ?array $tokenIds, int $page, ?int $perPage = null): array
    {
        $query = ApiActivityLog::query()
            ->where('token_type', ApiActivityLog::TOKEN_USER)
            ->where('user_id', $user->getAuthIdentifier())
            ->when($kind !== null, static fn ($query) => $query->where('kind', $kind))
            ->when($tokenIds !== null, static fn ($query) => $query->whereIn('token_id', $tokenIds ?? []));

        return ActivityPage::of(
            $query->orderByDesc('id')->paginate($perPage ?? ApiActivityLog::PER_PAGE, ['*'], 'page', $page),
            static fn (ApiActivityLog $row): array => [
                'id' => $row->id,
                'kind' => $row->kind,
                'token_id' => $row->token_id,
                'token_name' => $row->token_name,
                'engine_id' => $row->engine_id,
                'project' => $row->project,
                'operation' => $row->action,
                'method' => $row->method,
                'path' => $row->path,
                'status' => $row->status,
                'error_message' => $row->error_message,
                'duration_ms' => $row->duration_ms,
                'ip' => $row->ip,
                'created_at' => $row->created_at?->toJSON(),
            ],
        );
    }
}
