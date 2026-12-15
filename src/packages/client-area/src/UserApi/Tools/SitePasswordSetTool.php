<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `site_password_set`: the project's site password, set or changed.
 */
final class SitePasswordSetTool extends RouteTool
{
    public const string NAME = 'site_password_set';

    public const string ROUTE = 'client-area.projects.site_protection.password.update';

    public const string TOOLSET = 'site-protection';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set a project\'s site password',
            'description' => 'Ask every visitor of the project\'s domains for a password before any page. With `username`, the visitor must give that username too; without one any username is accepted. Setting it again replaces the password and signs every visitor out.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'password' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The password visitors must give.'],
                    'username' => ['type' => 'string', 'maxLength' => 64, 'description' => 'The username visitors must give; leave it out to accept any.'],
                ],
                'required' => ['name', 'password'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
