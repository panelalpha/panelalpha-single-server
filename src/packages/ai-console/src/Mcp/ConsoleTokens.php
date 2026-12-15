<?php

namespace PanelAlpha\AiConsole\Mcp;

use Illuminate\Support\Facades\Cache;
use PanelAlpha\AiConsole\Models\ConsoleToken;
use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Mcp\McpTokenService;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * The MCP key the console works with for a user. It is a Connect AI key like
 * any other (`McpTokenService::mint`): it reaches the user's projects with
 * the user's privileges, and is listed in Connect AI and in its activity log.
 * So the agent can do what the user's own assistant can, no more.
 *
 * A key the user deleted, revoked or let expire is minted again on the next
 * turn; one the panel refuses mid-turn is dropped ({@see forget()}), so the
 * next connection mints a fresh one.
 */
final class ConsoleTokens
{
    public function __construct(private readonly McpTokenService $tokens) {}

    public function for(PanelUser $user): ConsoleToken
    {
        $userId = self::userId($user);

        /** @var ConsoleToken */
        return Cache::lock('ai-console:token:'.$userId, 30)->block(20, function () use ($user, $userId): ConsoleToken {
            $row = ConsoleToken::query()->where('user_id', $userId)->first();
            if ($row !== null && $this->stillUsable($row)) {
                return $row;
            }
            $row?->delete();

            $minted = $this->tokens->mint($user, Settings::string('token_name', 'AI Console'));
            $keyId = Payload::int($minted['id'] ?? null);
            $plain = Payload::nullableString($minted['plain_text_token'] ?? null);
            if ($keyId === null || $plain === null || $plain === '') {
                throw new \UnexpectedValueException('The minted MCP key has no id or no secret.');
            }

            return ConsoleToken::query()->create([
                'user_id' => $userId,
                'user_api_token_id' => $keyId,
                'token' => $plain,
            ]);
        });
    }

    /** Drop the user's console key (the panel refused it); the next connection mints one. */
    public function forget(PanelUser $user): void
    {
        ConsoleToken::query()->where('user_id', self::userId($user))->delete();
    }

    /** The key is still the user's, live and unexpired: not deleted, revoked or expired in Connect AI. */
    private function stillUsable(ConsoleToken $row): bool
    {
        $key = UserApiToken::query()
            ->whereKey($row->user_api_token_id)
            ->ofUser($row->user_id)
            ->ofKind(UserApiKind::MCP)
            ->first();

        return $key !== null && $key->isUsable();
    }

    private static function userId(PanelUser $user): int
    {
        $id = Payload::int($user->getAuthIdentifier());
        if ($id === null) {
            throw new \UnexpectedValueException('A panel user without an id cannot own an AI Console key.');
        }

        return $id;
    }
}
