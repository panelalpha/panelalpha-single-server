<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `mysql_user_rename`: rename a MySQL user, the Engine's
 * `PUT /projects/{username}/mysql/users/{dbuser}/rename`. A WordPress site
 * that connects as the user gets the new name as `DB_USER`.
 */
final class MysqlUserRenameTool extends EngineTool
{
    use FollowsWordPressDatabaseUser;

    public const string NAME = 'mysql_user_rename';

    public const string TOOLSET = 'mysqlusers';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/mysql/users/{dbuser}/rename';

    public const array PATH = [
        'dbuser' => 'dbuser',
    ];

    public const array BODY = [
        'name' => 'new_dbuser',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Rename a MySQL user',
            'description' => 'Rename a MySQL user',
            'inputSchema' => self::input([
                'dbuser' => [
                    'type' => 'string',
                ],
                'new_dbuser' => [
                    'description' => 'Example: newname. Sent to the API as `name`.',
                    'type' => 'string',
                ],
            ], [
                'dbuser',
                'new_dbuser',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }

    protected function followInWordPress(Application $project, McpToolCall $call, NativeAnswer $answer): void
    {
        // The Engine answers the renamed MysqlUser, its `user` the stored
        // (prefixed) name; the Engine prefixes a name given without it.
        $renamed = Payload::object($answer->data['data'] ?? $answer->data);
        $name = Payload::nullableString($renamed['user'] ?? null);
        if ($name === null || $name === '') {
            $given = Payload::string($call->arguments['new_dbuser'] ?? '');
            $prefix = $project->mysqlPrefix();
            $name = $prefix !== '' && str_starts_with($given, $prefix) ? $given : $prefix.$given;
        }

        ServerAccountService::setWordPressConstant($project, 'DB_USER', $name);
    }
}
