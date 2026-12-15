<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * The plugins and themes a project's plan forbids: slugs that may not be
 * activated, and plugin and theme slugs that may not be installed. The 1.x
 * panel enforced them on the site; the Client Area refuses the same before it
 * asks the Engine. Community has no plans: nothing is forbidden.
 */
interface WordPressBlacklist
{
    /**
     * @return list<string>
     */
    public function pluginsNotToActivate(Application $application): array;

    /**
     * @return list<string>
     */
    public function pluginsNotToInstall(Application $application): array;

    /**
     * @return list<string>
     */
    public function themesNotToInstall(Application $application): array;
}
