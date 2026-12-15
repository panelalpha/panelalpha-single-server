<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Passport's refresh token store with an atomic rotation. The refresh grant
 * (league/oauth2-server's `RefreshTokenGrant`) checks that the old token is
 * not revoked, then revokes it and issues a new pair; Passport's revoke is an
 * unconditional update, so two requests with one refresh token could both get
 * a new live pair. The revoke only changes a token that is still live, and the
 * request whose revoke changed nothing lost the race: it gets the grant's own
 * `invalid_grant`.
 */
class RotatingRefreshTokenRepository extends RefreshTokenRepository
{
    /**
     * @throws OAuthServerException when another request already rotated the token
     */
    public function revokeRefreshToken(string $tokenId): void
    {
        $revoked = Passport::refreshToken()->newQuery()->whereKey($tokenId)->where('revoked', false)->update(['revoked' => true]);
        if ($revoked === 0) {
            throw OAuthServerException::invalidRefreshToken('Token has been revoked');
        }
    }
}
