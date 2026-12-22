<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;

/**
 * `backup_get`: get a project backup, the Engine's
 * `GET /projects/{username}/backups/{id}`, without the backup store's
 * `container.location`, the operator's directory or bucket. A client who is
 * not the operator gets nothing of the store: neither its container nor where
 * each item is kept in it.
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
        $data = self::withoutStore($answer->data);
        if (is_array($data['data'] ?? null)) {
            $data['data'] = self::withoutStore(Payload::object($data['data']));
        }

        return new NativeAnswer($data, $answer->status, $answer->engineId, $answer->project);
    }

    /**
     * @param  array<array-key, mixed>  $backup
     * @return array<array-key, mixed>
     */
    private static function withoutStore(array $backup): array
    {
        if (EngineText::showsBackupStore()) {
            if (is_array($backup['container'] ?? null)) {
                $backup['container'] = array_diff_key($backup['container'], ['location' => true]);
            }

            return $backup;
        }

        unset($backup['container'], $backup['container_id']);
        if (is_array($backup['items'] ?? null)) {
            $backup['items'] = array_map(static fn (array $item): array => array_diff_key($item, ['remote_path' => true]), Payload::objects($backup['items']));
        }
        $error = Payload::nullableString($backup['error'] ?? null);
        if ($error !== null) {
            $backup['error'] = EngineText::forClient(EngineText::redact($error));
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
