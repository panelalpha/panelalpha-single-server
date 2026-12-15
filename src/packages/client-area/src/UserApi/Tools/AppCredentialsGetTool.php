<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `app_credentials_get`: get the application's generated login. It runs the
 * Client Area's own route (`GET /projects/{id}/app-credentials`,
 * {@see \PanelAlpha\ClientArea\Http\Controllers\Project\AppCredentialsController}),
 * so a key, the AI Console and the browser read it under the same rules and
 * every reveal is on the project's Logs tab.
 */
final class AppCredentialsGetTool extends RouteTool
{
    public const string NAME = 'app_credentials_get';

    public const string ROUTE = 'client-area.projects.app_credentials';

    public const string TOOLSET = 'app-credentials';

    public const string ACCESS = 'secret';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get the application\'s generated login',
            'description' => 'The admin login the engine generated and seeded into the deployed app (from the recipe\'s `credentials:`), with `login_url`. `available: false` when the app declares none. Values are what the app was seeded with; a password changed inside the app later is not reflected. A password the app may never have taken (installed before the engine set its login) is left out, and `note` says what to use instead.',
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
