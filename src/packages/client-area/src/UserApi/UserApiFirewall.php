<?php

namespace PanelAlpha\ClientArea\UserApi;

use Closure;
use Illuminate\Http\Request;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ApiLogs\ApiActivityRecorder;
use PanelAlpha\ClientArea\ApiActivity\McpActivityRecorder;
use PanelAlpha\ClientArea\Contracts\UserApiGate;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthGrant;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The admin's kill switches and IP allowlists ({@see UserApiGate}) where a
 * user's key comes in, once the key is known and before any of its own rules:
 *
 * - `<panel>/mcp` for a user's MCP key ({@see userToken()}), with the key's
 *   own allowlist (a REST key is held to the same rules by the key gate,
 *   {@see \PanelAlpha\ClientArea\UserApi\Keys\ClientAreaKeyPolicy});
 * - `<panel>/mcp` for a Connect AI token ({@see connectAi()}), with the
 *   allowlist of its `mcp_tokens` row;
 * - `<panel>/mcp` for an OAuth bearer against the panel-wide rules, before
 *   its connection's key is made ({@see oauthConnection()}); the key's own
 *   rules follow as for any user token.
 *
 * Every refusal is in the API log: the key, the user, the client address and
 * the reason as the error (a REST row's status is `403`, an MCP row's
 * `error`; the action is the MCP tool called, else the JSON-RPC method).
 * Metadata only, as every API log writer ({@see ApiActivityRecorder}).
 */
final class UserApiFirewall
{
    public function __construct(
        private readonly UserApiGate $gate,
        private readonly ApiActivityRecorder $recorder,
    ) {}

    /**
     * Why a call with a user token is refused, or null.
     */
    public function userToken(Request $request, UserApiToken $token): ?string
    {
        $refusal = $this->gate->refusal($token->kind, $request->ip(), $token->allowed_ips);
        if ($refusal === null) {
            return null;
        }

        $this->logUserToken($request, $refusal, $token, $token->user_id, $token->kind === UserApiKind::MCP);

        return $refusal;
    }

    /**
     * Why an MCP call with a Connect AI token, or through an OAuth connection
     * of `$client`, is refused, or null.
     */
    public function connectAi(Request $request, McpToken $token, ?string $client): ?string
    {
        $refusal = $this->gate->refusal(UserApiKind::MCP, $request->ip(), $token->allowed_ips);
        if ($refusal !== null) {
            $this->logConnectAi($request, $refusal, $token, $token->user_id, $client);
        }

        return $refusal;
    }

    /**
     * Why an MCP call through an OAuth connection is refused by the panel-wide
     * switch and allowlist, or null: checked before the connection's first
     * call makes its key. The refusal is logged as the connection's key once
     * it has one, else as the client.
     *
     * @param  Closure(): string  $client  the connection's client name, read for the log
     */
    public function oauthConnection(Request $request, string $clientId, int $userId, Closure $client): ?string
    {
        $refusal = $this->gate->refusal(UserApiKind::MCP, $request->ip(), null);
        if ($refusal === null) {
            return null;
        }

        $tokenId = Payload::int(McpOAuthGrant::query()->where('oauth_client_id', $clientId)->where('user_id', $userId)->value('user_api_token_id'));
        $token = $tokenId === null ? null : UserApiToken::query()->whereKey($tokenId)->first();
        if ($token !== null) {
            $this->logUserToken($request, $refusal, $token, $userId, true);
        } else {
            $this->logConnectAi($request, $refusal, null, $userId, $client());
        }

        return $refusal;
    }

    private function logUserToken(Request $request, string $refusal, UserApiToken $token, int $userId, bool $mcp): void
    {
        $this->log($request, $refusal, [
            'kind' => $mcp ? ApiActivityLog::KIND_MCP : ApiActivityLog::KIND_REST,
            'token_type' => ApiActivityLog::TOKEN_USER,
            'token_id' => $token->id,
            'token_name' => $token->name,
            'user_id' => $userId,
            'action' => $mcp ? McpActivityRecorder::refusedAction($request) : null,
        ]);
    }

    private function logConnectAi(Request $request, string $refusal, ?McpToken $token, int $userId, ?string $client): void
    {
        $this->log($request, $refusal, [
            'kind' => ApiActivityLog::KIND_MCP,
            'token_type' => $client === null ? ApiActivityLog::TOKEN_MCP : ApiActivityLog::TOKEN_OAUTH,
            'token_id' => $token?->id,
            'token_name' => $client ?? ($token === null ? '' : $token->name),
            'user_id' => $userId,
            'engine_id' => $token === null ? 0 : $token->engine_id,
            'action' => McpActivityRecorder::refusedAction($request),
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function log(Request $request, string $refusal, array $row): void
    {
        $this->recorder->record([
            'engine_id' => 0,
            ...$row,
            'path' => '/'.$request->path(),
            'method' => $request->getMethod(),
            'status' => $row['kind'] === ApiActivityLog::KIND_MCP ? 'error' : '403',
            'error_message' => $refusal,
            'duration_ms' => 0,
            'ip' => $request->ip(),
        ]);
    }
}
