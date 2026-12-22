<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Projects\RunningDatabaseImport;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `wp_cli_run`: run a WP-CLI command, the Engine's
 * `POST /projects/{username}/wp/command`.
 */
final class WpCliRunTool extends EngineTool
{
    public const string NAME = 'wp_cli_run';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/command';

    /** A WP-CLI command (an import, a search-replace, a cron run) often takes longer than the connection's 30 s. */
    public const int ENGINE_TIMEOUT_SECONDS = 50;

    /** A command (a plugin's own too) can print without limit; the panel holds the answer about three times over. */
    public const int MAX_ANSWER_BYTES = 32 * 1024 * 1024;

    public const array BODY = [
        'args' => 'args',
        'path' => 'path',
        'service' => 'service',
    ];

    protected function call(McpToolCall $call): NativeAnswer
    {
        $run = fn (): NativeAnswer => parent::call($call);

        return self::importsDatabase(Payload::strings($call->arguments['args'] ?? null))
            ? RunningDatabaseImport::during(self::project($call)->id, $run)
            : $run();
    }

    /**
     * `wp db import`, whatever options stand before it.
     *
     * @param  list<string>  $args
     */
    private static function importsDatabase(array $args): bool
    {
        $words = array_values(array_filter($args, static fn (string $arg): bool => ! str_starts_with($arg, '-')));

        return array_slice($words, 0, 2) === ['db', 'import'];
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Run a WP-CLI command',
            'description' => 'Runs a raw WP-CLI argument list against the project\'s WordPress install. Optional `path` selects the install; omitted, the main domain document root is used. On a project running in its own containers, `path` is as the container sees it, and omitted, the engine finds the container with PHP and WordPress itself. If `--path=` is also present inside `args`, that value wins. Synchronous: the body is exit_code, stdout, and stderr.',
            'inputSchema' => self::input([
                'args' => [
                    'description' => 'Example: ["plugin","list","--format=json"].',
                    'type' => 'array',
                ],
                'path' => [
                    'description' => 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. A command that creates it (core download) needs it below an existing folder the project\'s account owns, such as the domain folder: the top of the home belongs to root. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory. Example: /home/demo/demo.example/public_html.',
                    'type' => 'string',
                ],
                'service' => [
                    'description' => 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
                    'type' => 'string',
                ],
            ], [
                'args',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
