<?php

namespace PanelAlpha\ClientArea\Support;

use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\ClientAreaSignOut;

/**
 * Forgets the session and the CSRF token, so the SPA's cookies are useless
 * afterwards.
 */
final class EndClientAreaSession implements ClientAreaSignOut
{
    public function signOut(Request $request, StatefulGuard $guard): void
    {
        $guard->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
