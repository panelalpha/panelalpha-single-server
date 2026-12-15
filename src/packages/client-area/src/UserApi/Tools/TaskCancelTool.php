<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * `task_cancel`: stop one of a project's queued or running tasks. A task that
 * has finished, or one nothing can stop, is the Engine's 409 and its message.
 */
final class TaskCancelTool extends TaskTool
{
    public const string NAME = 'task_cancel';

    public const string ROUTE_PATH = '/tasks/{id}/cancel';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Cancel a task',
            'description' => 'Cancel one of a project\'s queued or running tasks. A finished task, or one that cannot be stopped (a backup, restore, staging or push already running), is refused with the reason.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['name' => self::projectName(), 'id' => self::taskId()],
                'required' => ['name', 'id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }

    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = self::project($call);
        $id = Payload::int($this->task($call, $project)['id'] ?? null) ?? 0;

        try {
            $this->tasks($project)->cancel($id);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 409) {
                throw new UserApiRefusal(409, $e->getMessage());
            }

            throw $e;
        }

        return NativeAnswer::ofProject(['id' => $id, 'cancelled' => true], $project);
    }
}
