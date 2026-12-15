<?php

namespace PanelAlpha\ClientArea\Access;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Contracts\SingleServerDefaultUser;

/**
 * The default {@see SingleServerDefaultUser}: Community has one user, the
 * panel's own, so that user is the default one. The Community Client Area
 * ignores the flag anyway (`app.community_panel` hides the Admin Area links).
 */
final class OnlyUserIsDefault implements SingleServerDefaultUser
{
    public function isDefault(Authenticatable $user): bool
    {
        return true;
    }
}
