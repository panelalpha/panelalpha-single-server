<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The admin's kill switches and IP allowlists for the users' API keys: whether
 * a call of one kind ({@see \PanelAlpha\ClientArea\UserApi\UserApiKind}) from an
 * address may go on, before the token's own rules. Covers `<panel>/api` with a
 * REST key and `<panel>/mcp` (MCP keys, Connect AI tokens, OAuth connections).
 */
interface UserApiGate
{
    /**
     * Why the call is refused – the message the caller and the API log get –
     * or null when it may go on. `$keyIps` is the key's own allowlist as
     * stored (null or empty: any address).
     */
    public function refusal(string $kind, ?string $ip, mixed $keyIps): ?string;
}
