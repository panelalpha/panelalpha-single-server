<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `phpmyadmin_sso_token_create`: a one-time link that signs in to phpMyAdmin as the
 * project's database admin, as the Client Area's phpMyAdmin button makes it.
 */
final class PhpMyAdminSsoTokenCreateTool extends RouteTool
{
    public const string NAME = 'phpmyadmin_sso_token_create';

    public const string ROUTE = 'client-area.hosting.mysql.phpmyadmin_sso';

    public const string TOOLSET = 'phpmyadmin';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make a phpMyAdmin sign-in link',
            'description' => 'Make a one-time link that signs in to phpMyAdmin as the project\'s database admin. It is single use and expires soon; give it only to the person who should sign in.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
