<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `site_password_remove`: the project's site password, removed.
 */
final class SitePasswordRemoveTool extends RouteTool
{
    public const string NAME = 'site_password_remove';

    public const string ROUTE = 'client-area.projects.site_protection.password.destroy';

    public const string TOOLSET = 'site-protection';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Remove a project\'s site password',
            'description' => 'Stop asking visitors for a password. The password is not kept, so the site answers anyone who reaches it. Ask the user to confirm first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
