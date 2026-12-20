<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use League\OAuth2\Server\Exception\OAuthServerException;
use PanelAlpha\ClientArea\Mcp\McpTurnedOff;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * No authorization code and no access token for `/mcp` while MCP is off for
 * the user (the panel's switch or the policy): Passport issues a code without
 * the consent page for a client the user approved before, and the token
 * endpoint would exchange a code or a refresh token.
 */
final class McpOAuthIssueGuard
{
    public function __construct(
        private readonly McpOAuthTokens $connections,
        private readonly UserApiAccess $access,
    ) {}

    /**
     * @throws OAuthServerException `access_denied`, sent to `$redirectUri` when given
     */
    public function assertMayIssue(?string $userIdentifier, ?string $redirectUri = null): void
    {
        $userId = Payload::int($userIdentifier);
        $user = $userId === null ? null : $this->connections->userOf($userId);
        $refusal = $user === null ? null : $this->access->issueRefusal($user, UserApiKind::MCP);
        if ($refusal !== null) {
            throw OAuthServerException::accessDenied(McpTurnedOff::forUser($refusal), $redirectUri);
        }
    }
}
