<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `backup_get`: get a project backup, the Engine's
 * `GET /projects/{username}/backups/{id}`, without the backup store's
 * `container.location`: the operator's directory or bucket on the server, not
 * the client's. The store's name and driver stay.
 */
final class BackupGetTool extends EngineTool
{
    public const string NAME = 'backup_get';

    public const string TOOLSET = 'backups';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/backups/{id}';

    public const array PATH = [
        'id' => 'id',
    ];

    protected function call(McpToolCall $call): NativeAnswer
    {
        $answer = parent::call($call);
        $data = self::withoutLocation($answer->data);
        if (is_array($data['data'] ?? null)) {
            $data['data'] = self::withoutLocation($data['data']);
        }

        return new NativeAnswer($data, $answer->status, $answer->engineId, $answer->project);
    }

    /**
     * @param  array<array-key, mixed>  $backup
     * @return array<array-key, mixed>
     */
    private static function withoutLocation(array $backup): array
    {
        $container = $backup['container'] ?? null;
        if (is_array($container)) {
            unset($container['location']);
            $backup['container'] = $container;
        }

        return $backup;
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get a project backup',
            'description' => 'Get a project backup',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
            ], [
                'id',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
