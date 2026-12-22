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

    public const int ENGINE_TIMEOUT_SECONDS = 50;

    /**
     * The longest a command may run: with the Engine's 5 s of grace for one that ignores SIGTERM, its answer still
     * comes inside {@see ENGINE_TIMEOUT_SECONDS}. A call cut off by the panel would lose the output and the exit code.
     */
    private const int MAX_COMMAND_SECONDS = 40;

    public const array DEFAULTS = ['timeout' => self::MAX_COMMAND_SECONDS];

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
            'description' => 'Runs one command as the project user inside its container, the way an SSH session would — the command line reaches bash intact, so pipes, redirection and globs work. A non-zero exit is reported in the response, not as an HTTP error. Dind projects only. A command may run for 40 seconds at most: start longer work in the background with its output in a file (`nohup … > job.log 2>&1 &`), and read that file with a later call.',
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
                    'description' => 'Seconds before the command is killed (1-40, default 40); a killed command answers exit_code 124, or 137 when it ignored SIGTERM. A longer timeout is refused and the command is not run.',
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_COMMAND_SECONDS,
                ],
            ], [
                'command',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
