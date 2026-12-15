<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether a panel-wide switch has a kind of the users' API on, whatever
 * address a key calls from, for `GET /user-api/status` beside the
 * {@see UserApiPolicy}. The Community panel binds the owner's REST and MCP
 * switches, which its policy does not know.
 */
interface UserApiSwitches
{
    public function on(string $kind): bool;
}
