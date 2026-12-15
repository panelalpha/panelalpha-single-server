<?php

namespace PanelAlpha\Community\ApiAccess;

use Illuminate\Support\Carbon;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthEngineToken;
use PanelAlpha\EngineClient\Api\McpApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineException;

/**
 * How many MCP tokens made by hand can still call `<panel>/mcp`, neither
 * revoked nor expired: the MCP keys and the older Engine MCP tokens (recorded
 * and live on their Engine). An OAuth connection's is not counted. When an
 * Engine cannot list its tokens, every recorded one there counts; with no
 * Engine token recorded, no Engine is asked.
 */
final class McpTokenCount
{
    public function __construct(private readonly EngineResolver $engines) {}

    public function active(): int
    {
        return $this->activeKeys() + $this->activeEngineTokens();
    }

    private function activeKeys(): int
    {
        return UserApiToken::query()
            ->ofKind(UserApiKind::MCP)
            ->madeByOAuth(false)
            ->usable()
            ->count();
    }

    private function activeEngineTokens(): int
    {
        $rows = McpToken::query()
            ->whereIn('engine_id', $this->engines->engineIds())
            ->whereNotIn('id', McpOAuthEngineToken::query()->select('mcp_token_id'))
            ->get()
            ->groupBy('engine_id');

        $count = 0;
        foreach ($rows as $engineId => $engineRows) {
            $live = $this->liveIds((int) $engineId);
            $count += $live === null
                ? $engineRows->count()
                : $engineRows->filter(static fn (McpToken $row): bool => in_array($row->engine_token_id, $live, true))->count();
        }

        return $count;
    }

    /**
     * @return list<int>|null null when the Engine cannot list its tokens
     */
    private function liveIds(int $engineId): ?array
    {
        try {
            $tokens = (new McpApi($this->engines->forEngine($engineId)))->tokens();
        } catch (EngineException $e) {
            report($e);

            return null;
        }

        $live = [];
        foreach ($tokens as $token) {
            $id = Payload::int($token['id'] ?? null);
            if ($id !== null && self::live($token)) {
                $live[] = $id;
            }
        }

        return $live;
    }

    /**
     * @param  array<string, mixed>  $token  the Engine's token
     */
    private static function live(array $token): bool
    {
        $expiresAt = Payload::nullableString($token['expires_at'] ?? null);

        return ($token['revoked_at'] ?? null) === null
            && ($expiresAt === null || Carbon::parse($expiresAt)->isFuture());
    }
}
