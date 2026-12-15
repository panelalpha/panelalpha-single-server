<?php

namespace PanelAlpha\ClientArea\UserApi;

use PanelAlpha\ClientArea\Contracts\UserApiSwitches;

/**
 * No panel-wide switch beside the {@see \PanelAlpha\ClientArea\Contracts\UserApiPolicy}.
 */
final class UserApiSwitchesOn implements UserApiSwitches
{
    public function on(string $kind): bool
    {
        return true;
    }
}
