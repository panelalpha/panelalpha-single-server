<?php

namespace PanelAlpha\ClientArea\UserApi;

/**
 * The two kinds of user API key: `rest` calls the Client Area's own
 * `<panel>/api` routes, `mcp` reaches `<panel>/mcp`.
 */
final class UserApiKind
{
    public const string REST = 'rest';

    public const string MCP = 'mcp';

    /** @var list<string> */
    public const array ALL = [self::REST, self::MCP];
}
