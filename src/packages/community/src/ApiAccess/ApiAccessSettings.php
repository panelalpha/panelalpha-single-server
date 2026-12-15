<?php

namespace PanelAlpha\Community\ApiAccess;

use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\ApiAccessAnswer;
use PanelAlpha\ClientArea\UserApi\ApiAccessCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * The API access page: whether the REST API and MCP are on, how many keys of
 * each can still call, what a key can be limited to and where the REST API
 * is reached. Saving changes only the switches given.
 *
 * Both are the user API: REST keys call the Client Area's own `<panel>/api`
 * ({@see UserApiCatalogue::rest()}), MCP keys `<panel>/mcp`
 * ({@see UserApiCatalogue::mcp()}); the MCP keys are the ones made on the
 * Connect AI page and by an OAuth approval.
 */
final class ApiAccessSettings
{
    public function __construct(
        private readonly ApiAccessSwitches $switches,
        private readonly McpTokenCount $mcpTokens,
        private readonly PanelUrl $panelUrl,
        private readonly ApiAccessCatalogue $catalogue,
    ) {}

    /**
     * @return array{mcp: array{enabled: bool, active_tokens: int}, rest: array{enabled: bool, active_tokens: int, catalog_available: bool}, catalog: array{mcp: list<array<string, mixed>>, rest: list<array<string, mixed>>}, rest_base_url: string}
     */
    public function payload(PanelUser $owner): array
    {
        return [
            'mcp' => [
                'enabled' => $this->switches->mcpEnabled(),
                'active_tokens' => $this->mcpTokens->active(),
            ],
            'rest' => [
                'enabled' => $this->switches->restEnabled(),
                'active_tokens' => self::activeRestKeys($owner),
                'catalog_available' => true,
            ],
            'catalog' => $this->catalogue->both(),
            'rest_base_url' => ApiAccessAnswer::restBaseUrl($this->panelUrl),
        ];
    }

    /**
     * @param  array{rest_enabled?: bool, mcp_enabled?: bool}  $changes
     * @return array{mcp: array{enabled: bool, active_tokens: int}, rest: array{enabled: bool, active_tokens: int, catalog_available: bool}, catalog: array{mcp: list<array<string, mixed>>, rest: list<array<string, mixed>>}, rest_base_url: string}
     */
    public function save(PanelUser $owner, array $changes): array
    {
        if (array_key_exists('rest_enabled', $changes)) {
            $this->switches->saveRestEnabled($changes['rest_enabled']);
        }

        if (array_key_exists('mcp_enabled', $changes)) {
            $this->switches->saveMcpEnabled($changes['mcp_enabled']);
        }

        return $this->payload($owner);
    }

    private static function activeRestKeys(PanelUser $owner): int
    {
        return UserApiToken::query()
            ->ofUser($owner->getAuthIdentifier())
            ->ofKind(UserApiKind::REST)
            ->usable()
            ->count();
    }
}
