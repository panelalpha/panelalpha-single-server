<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\WordPressBlacklist;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Community: no plan, no blacklist.
 */
final class NoWordPressBlacklist implements WordPressBlacklist
{
    public function pluginsNotToActivate(Application $application): array
    {
        return [];
    }

    public function pluginsNotToInstall(Application $application): array
    {
        return [];
    }

    public function themesNotToInstall(Application $application): array
    {
        return [];
    }
}
