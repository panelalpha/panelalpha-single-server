<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Passport's authorization code store that makes no code while MCP is off
 * for the user ({@see McpOAuthIssueGuard}), and gives one code one token
 * pair: the code grant (league/oauth2-server's `AuthCodeGrant`) checks that
 * the code is not revoked, issues the pair, then revokes the code, and
 * Passport's revoke is an unconditional update, so two exchanges of one code
 * could both get a pair. The revoke only changes a code that is still live,
 * and the exchange whose revoke changed nothing lost the race: it gets
 * `invalid_grant` and its pair is never sent.
 */
class McpOAuthAuthCodeRepository extends AuthCodeRepository
{
    public function __construct(private readonly McpOAuthIssueGuard $guard) {}

    /**
     * @throws OAuthServerException
     */
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->guard->assertMayIssue($authCodeEntity->getUserIdentifier(), $authCodeEntity->getRedirectUri());

        parent::persistNewAuthCode($authCodeEntity);
    }

    /**
     * @throws OAuthServerException when another exchange already used the code
     */
    public function revokeAuthCode(string $codeId): void
    {
        $revoked = Passport::authCode()->newQuery()->whereKey($codeId)->where('revoked', false)->update(['revoked' => true]);
        if ($revoked === 0) {
            throw OAuthServerException::invalidGrant('Authorization code has been revoked');
        }
    }
}
