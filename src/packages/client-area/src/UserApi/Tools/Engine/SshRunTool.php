<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `ssh_run`: run a shell command inside the project container, the Engine's
 * `POST /projects/{username}/ssh/command`.
 */
final class SshRunTool extends EngineTool
{
    public const string NAME = 'ssh_run';

    public const string TOOLSET = 'ssh';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/ssh/command';

    public const array BODY = [
        'command' => 'command',
        'cwd' => 'cwd',
        'timeout' => 'timeout',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Run a shell command inside the project container',
            'description' => 'Runs one command as the project user inside its container, the way an SSH session would — the command line reaches bash intact, so pipes, redirection and globs work. A non-zero exit is reported in the response, not as an HTTP error. Dind projects only.',
            'inputSchema' => self::input([
                'command' => [
                    'description' => 'Example: ls -la && cat composer.json.',
                    'type' => 'string',
                ],
                'cwd' => [
                    'description' => 'Directory to run in; defaults to the account home directory. Example: /home/demo/project.',
                    'type' => 'string',
                ],
                'timeout' => [
                    'description' => 'Seconds before the command is killed (1-900, default 300); a killed command answers exit_code 124, or 137 when it ignored SIGTERM.',
                    'type' => 'integer',
                ],
            ], [
                'command',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
