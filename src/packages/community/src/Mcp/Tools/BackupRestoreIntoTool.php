<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use Throwable;

/**
 * `backup_restore_into`: the Engine's
 * `POST /projects/{username}/backups/{id}/restore-into`.
 *
 * The answer's `data.id` is the panel's project id, not the Engine's, so the
 * new project is mirrored right away (a failed mirror leaves `null`). The new
 * project is outside any project limit, so a token limited to some projects
 * may not call it, as it may not call `project_create_from_backup`.
 */
final class BackupRestoreIntoTool extends EngineTool
{
    public const string NAME = 'backup_restore_into';

    public const string TOOLSET = 'backups';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/backups/{id}/restore-into';

    public const array BODY = [
        'new_username' => 'new_name',
        'domain' => 'domain',
        'email' => 'email',
    ];

    public function __construct(EngineResolver $engines, private readonly ApplicationSynchronizer $synchronizer)
    {
        parent::__construct($engines);
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        UserApiAccess::assertNotProjectLimited($call->token, self::NAME);
        $answer = parent::call($call);
        $created = Payload::object($answer->data['data'] ?? null);
        if ($answer->status < 200 || $answer->status >= 300 || $call->project === null || $created === []) {
            return $answer;
        }

        try {
            $mirrored = $this->synchronizer->mirror($call->project->engine_id, $created, true);
        } catch (Throwable $e) {
            report($e);
            $mirrored = null;
        }
        $data = $answer->data;
        $data['data'] = ['id' => $mirrored?->id] + $created;

        return new NativeAnswer($data, $answer->status, $answer->engineId, $answer->project);
    }

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Restore a project backup into a new project',
            'description' => 'Creates a new project and restores this backup into it, leaving the project that owns the backup and its backups untouched. The application database is restored under the new project\'s prefix. Answers 202 with the new project and a `task_id`; poll `GET /projects/{new_username}` until `details.async_status.restore` is `completed` or `failed`. Files that hold the source\'s database password get the new project\'s login and domain. Only a container project\'s backup holding no database beside its application database can be restored this way. CLI equivalent: `php artisan project:backup:restore-into`.',
            'inputSchema' => self::input([
                'id' => [
                    'type' => 'integer',
                ],
                'new_name' => [
                    'description' => 'The new project\'s account name. It must be free on this engine. Example: shop2. Sent to the API as `new_username`.',
                    'type' => 'string',
                ],
                'domain' => [
                    'description' => 'The new project\'s main domain. Omitted, the engine allocates one.',
                    'type' => 'string',
                ],
                'email' => [
                    'type' => 'string',
                ],
            ], [
                'id',
                'new_name',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
