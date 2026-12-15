<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `site_protection_get`: a project's site protection: its site password state and IP rules.
 */
final class SiteProtectionGetTool extends RouteTool
{
    public const string NAME = 'site_protection_get';

    public const string ROUTE = 'client-area.projects.site_protection.show';

    public const string TOOLSET = 'site-protection';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Show a project\'s site protection',
            'description' => 'Whether the project\'s site password is on and the username it asks for (`password.username`, null: any username; the password is never answered), whether the server can require a username, and its IP rules (`ip_access.rules`: `id`, `action` allow or deny, `address`, `note`, `created_at`). `ip_access.supported` is false on a server that cannot restrict by IP; `ip_access.enforced` is false when the server\'s webserver does not apply the protection.',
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
