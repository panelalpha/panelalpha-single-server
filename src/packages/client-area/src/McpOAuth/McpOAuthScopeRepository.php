<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Laravel\Passport\Bridge\ScopeRepository;
use Laravel\Passport\ClientRepository;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Passport's scope store, which the token endpoint asks before it issues a
 * token for a code or a refresh token, and before it revokes the old ones:
 * while MCP is off for the user ({@see McpOAuthIssueGuard}) no token is
 * issued and the refresh token stays usable for when it is on again.
 */
class McpOAuthScopeRepository extends ScopeRepository
{
    public function __construct(ClientRepository $clients, private readonly McpOAuthIssueGuard $guard)
    {
        parent::__construct($clients);
    }

    /**
     * @throws OAuthServerException
     */
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null,
        ?string $authCodeId = null
    ): array {
        $this->guard->assertMayIssue($userIdentifier);

        return parent::finalizeScopes($scopes, $grantType, $clientEntity, $userIdentifier, $authCodeId);
    }
}
