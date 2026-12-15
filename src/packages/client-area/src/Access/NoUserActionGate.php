<?php

namespace PanelAlpha\ClientArea\Access;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\UserActionGate;

/**
 * No user is ever held (the host binds its user model's answer).
 */
final class NoUserActionGate implements UserActionGate
{
    public function refusal(Authenticatable $user, ?Request $request = null): ?string
    {
        return null;
    }
}
