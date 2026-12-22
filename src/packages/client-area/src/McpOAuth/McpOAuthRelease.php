<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Laravel\Passport\Passport;

/**
 * Ends OAuth connections on the panel's side: the client's Passport tokens
 * are revoked, so it can neither call nor refresh, and the user's choice is
 * forgotten, so the client has to ask the user again.
 */
final class McpOAuthRelease
{
    public function release(string $clientId, int $userId): void
    {
        $this->revokeTokens($clientId, $userId);
        McpOAuthGrant::query()->where('oauth_client_id', $clientId)->where('user_id', $userId)->delete();
    }

    /**
     * Every connection of the user, with any client: the user is archived or deleted.
     */
    public function releaseAllOf(int $userId): void
    {
        self::revoke(Passport::token()->newQuery()->where('user_id', $userId)->pluck('id')->all());
        McpOAuthGrant::query()->where('user_id', $userId)->delete();
    }

    /**
     * Revoke the client's Passport tokens for the user, access and refresh.
     */
    public function revokeTokens(string $clientId, int $userId): void
    {
        self::revoke(Passport::token()->newQuery()->where('client_id', $clientId)->where('user_id', $userId)->pluck('id')->all());
    }

    /**
     * @param  array<array-key, mixed>  $tokenIds  Passport access token ids
     */
    private static function revoke(array $tokenIds): void
    {
        Passport::token()->newQuery()->whereKey($tokenIds)->update(['revoked' => true]);
        Passport::refreshToken()->newQuery()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
    }
}
