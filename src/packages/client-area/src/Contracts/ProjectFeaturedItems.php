<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * The featured plugins and themes of a project's "Add new" pages: the items of
 * the admin's packages on the project's plan and service, in the old
 * `DatabasePluginResource` / `DatabaseThemeResource` shape
 * (`router/fetchData.js:168-176`, :209-217). Each item carries its
 * wordpress.org `slug`. Community has no admin catalog and lists nothing.
 */
interface ProjectFeaturedItems
{
    /**
     * @return list<array<string, mixed>>
     */
    public function plugins(Application $application): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function themes(Application $application): array;
}
