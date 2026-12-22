<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use Illuminate\Contracts\Cache\LockTimeoutException;
use PanelAlpha\ClientArea\Hosting\FileTreeGuard;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * `file_move_contents`: move the immediate children of a directory, the Engine's
 * `POST /projects/{username}/files/move-contents`. It replaces files whose names
 * are not known here, so it takes its turn with every save of the project's files.
 */
final class FileMoveContentsTool extends EngineTool
{
    public const string NAME = 'file_move_contents';

    public const string TOOLSET = 'files';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/files/move-contents';

    public const array BODY = [
        'source_path' => 'source_path',
        'dest_path' => 'dest_path',
        'override' => 'override',
    ];

    public function __construct(EngineResolver $engines, private readonly FileTreeGuard $tree)
    {
        parent::__construct($engines);
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        try {
            return $this->tree->inTurn(self::project($call)->id, fn (): NativeAnswer => parent::call($call));
        } catch (LockTimeoutException) {
            throw new UserApiRefusal(409, 'Another change to this project\'s files is still running, so nothing was moved. Try again in a moment.');
        }
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Move the immediate children of a directory',
            'description' => 'Move the immediate children of a directory',
            'inputSchema' => self::input([
                'source_path' => [
                    'description' => 'Example: /example.com/public_html/incoming.',
                    'type' => 'string',
                ],
                'dest_path' => [
                    'description' => 'Example: /example.com/public_html.',
                    'type' => 'string',
                ],
                'override' => [
                    'type' => 'boolean',
                ],
            ], [
                'source_path',
                'dest_path',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
