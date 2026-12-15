<?php

namespace PanelAlpha\ClientArea\Tasks;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\TaskList;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineHealth;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * The Tasks list of a user of a panel with several users: the tasks of the
 * projects the user sees ({@see ApplicationRepository::forUser()}: their own,
 * the ones shared with them and the stagings of either), whoever started
 * them, and nothing else – no other user's project and no task of the panel
 * or the Engine itself. The rows are the Community panel's ({@see TaskRow}).
 * The controller's default {@see TaskList}: every panel with several users.
 *
 * The Engine filters its task list by one project (`username`), so each
 * project's newest tasks are read on its own Engine with the same status and
 * action filters, merged newest first and paged here. Every project's total
 * is the Engine's, so the paging is exact; a page reads at most
 * {@see PROJECT_WINDOW} tasks of one project (the Engine keeps far fewer).
 *
 * A task id is only unique on its Engine: with more than one Engine the rows
 * carry `"<engineId>:<taskId>"`, as the Admin Area's Tasks pages do. One
 * Engine never hides the others: with more than one Engine, one whose
 * breaker is open is not asked and one whose call fails is reported and left
 * out; only when no Engine answers is the first failure raised. With one
 * Engine its failure is raised (`EngineErrors` renders it).
 */
final class ProjectTaskList implements TaskList
{
    private const int DEFAULT_PER_PAGE = 50;

    /** The Engine's largest page (`TaskListRequest`: `per_page` 1-200). */
    private const int ENGINE_PAGE = 200;

    /** The newest tasks of one project a page reads at most. */
    public const int PROJECT_WINDOW = 1000;

    public function __construct(
        private readonly EngineResolver $engines,
        private readonly ApplicationRepository $applications,
        private readonly EngineHealth $health,
    ) {}

    public function page(Authenticatable $user, array $filters, ?Application $project = null): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE));
        $wanted = min($page * $perPage, self::PROJECT_WINDOW);

        $query = ['scope' => 'all'];
        foreach (['status', 'action'] as $key) {
            if (isset($filters[$key])) {
                $query[$key] = $filters[$key];
            }
        }

        $multi = count($this->engines->engineIds()) > 1;
        $projects = $project !== null ? new Collection([$project]) : $this->applications->forUser($user, false);
        $projects->load('stagingOf');

        /** @var list<array{task: array<string, mixed>, project: Application, engine_id: int}> $tasks */
        $tasks = [];
        $total = 0;
        $leftOut = [];
        $failure = null;
        $answered = false;
        foreach ($projects as $candidate) {
            $username = $candidate->engine_username;
            $engineId = $candidate->engine_id;
            if ($username === '' || isset($leftOut[$engineId])) {
                continue;
            }
            if ($multi && $this->health->isDown($engineId)) {
                $leftOut[$engineId] = true;
                $failure ??= new EngineUnavailableException("Engine #{$engineId} is down; its tasks are left out.");

                continue;
            }

            $newest = [];
            $count = 0;
            try {
                [$newest, $count] = $this->newest($engineId, $query + ['username' => $username], $wanted);
            } catch (EngineException|EngineValidationException $e) {
                if (! $multi) {
                    throw $e;
                }
                report($e);
                $leftOut[$engineId] = true;
                $failure ??= $e;

                continue;
            }

            $answered = true;
            $total += $count;
            foreach ($newest as $task) {
                $tasks[] = ['task' => $task, 'project' => $candidate, 'engine_id' => $engineId];
            }
        }

        if (! $answered && $failure !== null) {
            throw $failure;
        }

        usort($tasks, static fn (array $a, array $b): int => [
            Payload::string($b['task']['queued_at'] ?? ''),
            Payload::int($b['task']['id'] ?? null) ?? 0,
            $b['engine_id'],
        ] <=> [
            Payload::string($a['task']['queued_at'] ?? ''),
            Payload::int($a['task']['id'] ?? null) ?? 0,
            $a['engine_id'],
        ]);

        $rows = [];
        foreach (array_slice($tasks, ($page - 1) * $perPage, $perPage) as $row) {
            $taskId = Payload::int($row['task']['id'] ?? null);
            $rows[] = TaskRow::present(
                $row['task'],
                $row['project'],
                $multi && $taskId !== null ? $row['engine_id'].':'.$taskId : null,
            );
        }

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    /**
     * The log of a task of one of the projects the user sees, on that
     * project's Engine; any other task is a 404.
     */
    public function logs(Authenticatable $user, string $id, int $afterId = 0): array
    {
        $parsed = TaskLog::parseId($id, $this->engines->engineIds(), $this->engines->defaultEngineId());
        if ($parsed === null) {
            throw new ModelNotFoundException('Unknown task.');
        }
        [$engineId, $taskId] = $parsed;

        $usernames = $this->applications->forUser($user, false)
            ->filter(static fn (Application $project): bool => (int) $project->engine_id === $engineId && $project->engine_username !== '')
            ->map(static fn (Application $project): string => (string) $project->engine_username)
            ->all();

        return TaskLog::read(
            new TasksApi($this->engines->forEngine($engineId)),
            $id,
            $taskId,
            $afterId,
            static fn (?string $username): bool => $username !== null && in_array($username, $usernames, true),
        );
    }

    /**
     * One project's newest tasks (at most `$wanted`) and how many it has.
     *
     * @param  array<string, int|string>  $query
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function newest(int $engineId, array $query, int $wanted): array
    {
        $api = new TasksApi($this->engines->forEngine($engineId));
        $tasks = [];
        $page = 1;
        do {
            $result = $api->list($query + ['per_page' => min(self::ENGINE_PAGE, $wanted), 'page' => $page]);
            foreach ($result['tasks'] as $task) {
                $tasks[] = $task;
            }
            $page++;
        } while ($page <= $result['last_page'] && count($tasks) < $wanted && $result['tasks'] !== []);

        return [array_slice($tasks, 0, $wanted), $result['total']];
    }
}
