<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Laravel\Passport\Bridge\AuthCodeRepository;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Passport's authorization code store that makes no code while MCP is off
 * for the user ({@see McpOAuthIssueGuard}).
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
}
