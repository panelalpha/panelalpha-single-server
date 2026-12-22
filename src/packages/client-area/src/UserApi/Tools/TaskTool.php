<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * A tool on one project's Engine tasks. Task ids are numbered per Engine, so
 * every task tool takes the project as `name`: the call goes to that
 * project's Engine with the panel's own Engine token, and a task is answered
 * only when the Engine says it belongs to that project. Any other task, one
 * of another project or none at all, is the same "Unknown task.".
 */
abstract class TaskTool extends McpTool
{
    /** @var string */
    public const string TOOLSET = 'tasks';

    public const string UNKNOWN = 'Unknown task.';

    /**
     * The tool's route under its project ({@see ProjectToolRoutes}), `{id}`
     * the task's.
     *
     * @var string
     */
    public const string ROUTE_PATH = '';

    public function __construct(private readonly EngineResolver $engines) {}

    protected function tasks(Application $project): TasksApi
    {
        return new TasksApi($this->engines->forEngine($project->engine_id));
    }

    /**
     * The task the call's `id` names, with its first log page, when it is the
     * project's.
     *
     * @return array<string, mixed>
     *
     * @throws UserApiRefusal
     */
    protected function task(McpToolCall $call, Application $project): array
    {
        $id = Payload::int($call->arguments['id'] ?? null);
        if ($id === null || $id < 1) {
            throw new UserApiRefusal(422, 'Pass the task\'s id as `id`.');
        }

        try {
            $task = $this->tasks($project)->show($id);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 404) {
                throw UserApiRefusal::notFound(self::UNKNOWN);
            }

            throw $e;
        }

        if (Payload::nullableString($task['username'] ?? null) !== (string) $project->engine_username) {
            throw UserApiRefusal::notFound(self::UNKNOWN);
        }

        return self::forClient($task);
    }

    /**
     * The task with its failure and its log lines as the Client Area words a
     * backup store's failure ({@see EngineText::forClient()}).
     *
     * @param  array<string, mixed>  $task
     * @return array<string, mixed>
     */
    protected static function forClient(array $task): array
    {
        $details = Payload::object($task['details'] ?? null);
        $error = Payload::nullableString($details['error'] ?? null);
        if ($error !== null) {
            $task['details'] = array_replace($details, ['error' => EngineText::forClient(EngineText::redact($error))]);
        }
        if (is_array($task['logs'] ?? null)) {
            $task['logs'] = EngineText::logLinesForClient(Payload::objects($task['logs']));
        }

        return $task;
    }

    /**
     * @return array{type: string, minimum: int, description: string}
     */
    protected static function taskId(): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'description' => 'The task\'s id, as the tool that started it answered it.'];
    }
}
