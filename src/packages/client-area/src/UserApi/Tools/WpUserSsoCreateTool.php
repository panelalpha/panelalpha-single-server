<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_user_sso_create`: a one-time link that signs a WordPress user in,
 * as the Client Area's "Log in as" makes it.
 */
final class WpUserSsoCreateTool extends RouteTool
{
    public const string NAME = 'wp_user_sso_create';

    public const string ROUTE = 'client-area.projects.wordpress.sso_url';

    public const string TOOLSET = 'wp-sso';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const array FIELDS = ['user' => 'user_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Make a WordPress sign-in link',
            'description' => 'Make a one-time link that signs a WordPress user of the project in, without their password. Answers `sso_url`; give it only to the person who should sign in.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The WordPress user\'s id, as wp_user_list answers it.'],
                ],
                'required' => ['name', 'user_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
