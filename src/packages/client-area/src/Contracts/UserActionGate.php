<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * What a signed-in user must do before the panel answers anything else (old
 * `EnforceUserActionMiddleware`): change a password the admin made them
 * change, or set up admin-forced two-factor authentication. Asked by the
 * Client Area routes, the user API and MCP.
 */
interface UserActionGate
{
    /**
     * The 403 message the request is refused with, or null. `$request` is
     * the Client Area request (its route may be the one the user acts
     * through); null for a user API or MCP call.
     */
    public function refusal(Authenticatable $user, ?Request $request = null): ?string;
}
