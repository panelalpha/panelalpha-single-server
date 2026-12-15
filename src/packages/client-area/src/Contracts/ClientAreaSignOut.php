<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;

/**
 * The Client Area's Log Out. Community ends the whole session; the paid Admin
 * Area shares that session with the admin after "login as user", where only
 * the user's sign-in may end.
 */
interface ClientAreaSignOut
{
    public function signOut(Request $request, StatefulGuard $guard): void;
}
