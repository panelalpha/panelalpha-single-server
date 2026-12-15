<?php

namespace PanelAlpha\ClientArea\UserApi;

use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\UserApiToken;

/**
 * The API access answer (`GET /api/connect-ai/api-access`) for a user of a
 * panel with several users, whom `/home` lets choose a Connect AI token's
 * commands: whether the REST API and MCP are on for them (the edition's
 * {@see UserApiPolicy}), how many of their own keys can still call, what a
 * key can be limited to and where the REST API is reached. The same shape as
 * the Community owner's answer; the switches themselves are not the user's
 * to change here.
 */
final class ApiAccessAnswer
{
    public function __construct(
        private readonly UserApiPolicy $policy,
        private readonly ApiAccessCatalogue $catalogue,
        private readonly PanelUrl $panelUrl,
    ) {}

    /**
     * @return array{mcp: array{enabled: bool, active_tokens: int}, rest: array{enabled: bool, active_tokens: int, catalog_available: bool}, catalog: array{mcp: list<array<string, mixed>>, rest: list<array<string, mixed>>}, rest_base_url: string}
     */
    public function payload(PanelUser $user): array
    {
        return [
            'mcp' => [
                'enabled' => $this->policy->enabled($user, UserApiKind::MCP),
                'active_tokens' => self::activeKeys($user, UserApiKind::MCP),
            ],
            'rest' => [
                'enabled' => $this->policy->enabled($user, UserApiKind::REST),
                'active_tokens' => self::activeKeys($user, UserApiKind::REST),
                'catalog_available' => true,
            ],
            'catalog' => $this->catalogue->both($user),
            'rest_base_url' => self::restBaseUrl($this->panelUrl),
        ];
    }

    /** Where REST clients reach the panel's REST API. */
    public static function restBaseUrl(PanelUrl $panelUrl): string
    {
        return rtrim($panelUrl->base(), '/').UserApiDocument::PATH;
    }

    /**
     * The user's keys of that kind that can still call, an OAuth connection's
     * aside.
     */
    private static function activeKeys(PanelUser $user, string $kind): int
    {
        return UserApiToken::query()
            ->ofUser($user->getAuthIdentifier())
            ->ofKind($kind)
            ->madeByOAuth(false)
            ->usable()
            ->count();
    }
}
