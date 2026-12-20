<?php

namespace PanelAlpha\Community\ApiAccess;

use PanelAlpha\ClientArea\Contracts\McpAvailability;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Contracts\UserApiGate;
use PanelAlpha\ClientArea\Contracts\UserApiSwitches;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * Whether the REST API and MCP are on: a REST key on `<panel>/api`, or
 * `<panel>/mcp`, is refused every call while its switch is off. Each is on until the owner
 * turns it off. What a key may reach is the key's own limit. The Community
 * panel's {@see UserApiGate}: the REST switch (MCP's is {@see McpAvailability},
 * checked before any key) and no allowlist. Both are its {@see UserApiSwitches},
 * which `GET /user-api/status` reports.
 */
final class ApiAccessSwitches implements McpAvailability, UserApiGate, UserApiSwitches
{
    public const string REST_OFF = UserApiAccess::REST_OFF;

    public const string REST_ENABLED = 'userapp.api-access.rest-enabled';

    public const string MCP_ENABLED = 'userapp.api-access.mcp-enabled';

    public function __construct(private readonly PanelSettings $settings) {}

    public function enabled(): bool
    {
        return $this->mcpEnabled();
    }

    public function refusal(string $kind, ?string $ip, mixed $keyIps): ?string
    {
        // MCP's switch is the panel's McpAvailability, checked before any key.
        return $kind === UserApiKind::REST && ! $this->restEnabled() ? self::REST_OFF : null;
    }

    public function on(string $kind): bool
    {
        return $kind === UserApiKind::MCP ? $this->mcpEnabled() : $this->restEnabled();
    }

    public function restEnabled(): bool
    {
        return $this->settings->get(self::REST_ENABLED) !== '0';
    }

    public function mcpEnabled(): bool
    {
        return $this->settings->get(self::MCP_ENABLED) !== '0';
    }

    public function saveRestEnabled(bool $enabled): void
    {
        $this->settings->set(self::REST_ENABLED, $enabled ? '1' : '0');
    }

    public function saveMcpEnabled(bool $enabled): void
    {
        $this->settings->set(self::MCP_ENABLED, $enabled ? '1' : '0');
    }
}
