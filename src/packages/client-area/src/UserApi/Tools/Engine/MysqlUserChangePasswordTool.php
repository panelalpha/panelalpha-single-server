<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `mysql_user_change_password`: change a MySQL user password, the Engine's
 * `PUT /projects/{username}/mysql/users/{dbuser}/change-password`. A
 * WordPress site that connects as the user gets the new password as
 * `DB_PASSWORD`.
 */
final class MysqlUserChangePasswordTool extends EngineTool
{
    use FollowsWordPressDatabaseUser;

    public const string NAME = 'mysql_user_change_password';

    public const string TOOLSET = 'mysqlusers';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/mysql/users/{dbuser}/change-password';

    public const array PATH = [
        'dbuser' => 'dbuser',
    ];

    public const array BODY = [
        'password' => 'password',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a MySQL user password',
            'description' => 'Change a MySQL user password',
            'inputSchema' => self::input([
                'dbuser' => [
                    'type' => 'string',
                ],
                'password' => [
                    'description' => 'Example: NewSecureP@ss1.',
                    'type' => 'string',
                ],
            ], [
                'dbuser',
                'password',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }

    protected function followInWordPress(Application $project, McpToolCall $call, NativeAnswer $answer): void
    {
        ServerAccountService::setWordPressConstant($project, 'DB_PASSWORD', Payload::string($call->arguments['password'] ?? ''));
    }
}
