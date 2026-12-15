<?php

namespace PanelAlpha\Community\Tasks;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\TaskList;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Tasks\TaskLog;
use PanelAlpha\ClientArea\Tasks\TaskRow;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * The Community panel's Tasks list: one page of its Engine's whole task list
 * (the owner's panel, so system tasks too), each row linked to the panel
 * project that owns the Engine `username` ({@see TaskRow}).
 *
 * Engine exceptions are not caught: `EngineErrors` renders them.
 */
final class EngineTaskList implements TaskList
{
    private const int DEFAULT_PER_PAGE = 50;

    public function __construct(
        private readonly EngineResolver $engines,
        private readonly ApplicationRepository $applications,
    ) {}

    public function page(Authenticatable $user, array $filters, ?Application $project = null): array
    {
        $query = $filters + ['scope' => 'all'];
        if ($project !== null) {
            $query['username'] = (string) $project->engine_username;
        }

        $result = (new TasksApi($this->engines->forEngine($this->engines->defaultEngineId())))->list($query);

        $projects = $this->applications->forUser($user, false)->load('stagingOf')->keyBy('engine_username');

        $rows = [];
        foreach ($result['tasks'] as $task) {
            $username = Payload::nullableString($task['username'] ?? null);
            $rows[] = TaskRow::present($task, $username !== null ? $projects->get($username) : null);
        }

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => (int) ($filters['page'] ?? 1),
                'last_page' => $result['last_page'],
                'per_page' => (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE),
                'total' => $result['total'],
            ],
        ];
    }

    /**
     * The log of any task of the Engine: the owner's list shows them all,
     * system tasks too.
     */
    public function logs(Authenticatable $user, string $id, int $afterId = 0): array
    {
        $engineId = $this->engines->defaultEngineId();
        $parsed = TaskLog::parseId($id, [$engineId], $engineId);
        if ($parsed === null) {
            throw new ModelNotFoundException('Unknown task.');
        }

        return TaskLog::read(new TasksApi($this->engines->forEngine($engineId)), $id, $parsed[1], $afterId, static fn (): bool => true);
    }
}
