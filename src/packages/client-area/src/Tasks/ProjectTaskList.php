<?php

namespace PanelAlpha\ClientArea\Tasks;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\TaskList;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;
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
 * The Engine filters its task list by one project (`username`), so a few
 * projects' newest tasks are read one by one on their own Engine with the same
 * status and action filters, merged newest first and paged here. Every
 * project's total is the Engine's, so the paging is exact; a page reads at
 * most {@see PROJECT_WINDOW} tasks of one project (the Engine keeps far fewer).
 * For many projects the Engine's whole list is read instead when that takes
 * fewer calls ({@see serverWide()}), and only the user's tasks are kept of it.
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

    /** From how many projects on one Engine its whole task list may be read instead of each project's. */
    private const int MANY_PROJECTS = 10;

    /** One full page of the whole list costs the Engine about as much as this many reads of one project. */
    private const int PAGE_COST = 4;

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
        $multi = count($this->engines->engineIds()) > 1;
        $projects = $project !== null ? new Collection([$project]) : $this->applications->forUser($user, false);
        $projects->load('stagingOf');

        [$tasks, $total] = $this->collect($projects, self::engineQuery($filters), min($page * $perPage, self::PROJECT_WINDOW), $multi);

        return [
            'data' => self::rows(array_slice(self::newestFirst($tasks), ($page - 1) * $perPage, $perPage), $multi),
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    /**
     * The Engine's task list query: every task, with the page's status and
     * action filters.
     *
     * @param  array<string, int|string>  $filters
     * @return array<string, int|string>
     */
    private static function engineQuery(array $filters): array
    {
        $query = ['scope' => 'all'];
        foreach (['status', 'action'] as $key) {
            if (isset($filters[$key])) {
                $query[$key] = $filters[$key];
            }
        }

        return $query;
    }

    /**
     * Every project's newest tasks and the sum of their totals. An Engine
     * that is down or fails is left out; only when no Engine answers is the
     * first failure raised.
     *
     * @param  Collection<int, Application>  $projects
     * @param  array<string, int|string>  $query
     * @return array{0: list<array{task: array<string, mixed>, project: Application, engine_id: int}>, 1: int}
     *
     * @throws EngineException|EngineValidationException
     */
    private function collect(Collection $projects, array $query, int $wanted, bool $multi): array
    {
        $byEngine = [];
        foreach ($projects as $project) {
            if ($project->engine_username !== '') {
                $byEngine[(int) $project->engine_id][$project->engine_username] = $project;
            }
        }

        $tasks = [];
        $total = 0;
        $failure = null;
        $answered = false;
        foreach ($byEngine as $engineId => $onEngine) {
            $read = $this->readEngine($engineId, $onEngine, $query, $wanted, $multi);
            if (! is_array($read)) {
                $failure ??= $read;

                continue;
            }

            $answered = true;
            $total += $read[1];
            foreach ($read[0] as [$task, $project]) {
                $tasks[] = ['task' => $task, 'project' => $project, 'engine_id' => $engineId];
            }
        }

        if (! $answered && $failure !== null) {
            throw $failure;
        }

        return [$tasks, $total];
    }

    /**
     * The newest tasks of the projects on one Engine and their total, or why
     * the Engine is left out: with more than one Engine, one whose breaker is
     * open is not asked and one whose call fails is reported. With one Engine
     * its failure is raised.
     *
     * @param  array<string, Application>  $projects  by their Engine username
     * @param  array<string, int|string>  $query
     * @return array{0: list<array{array<string, mixed>, Application}>, 1: int}|EngineException|EngineValidationException
     *
     * @throws EngineException|EngineValidationException
     */
    private function readEngine(int $engineId, array $projects, array $query, int $wanted, bool $multi): array|EngineException|EngineValidationException
    {
        if ($multi && $this->health->isDown($engineId)) {
            return new EngineUnavailableException("Engine #{$engineId} is down; its tasks are left out.");
        }

        try {
            $all = count($projects) >= self::MANY_PROJECTS ? $this->serverWide($engineId, $projects, $query) : null;

            return $all ?? $this->oneByOne($engineId, $projects, $query, $wanted);
        } catch (EngineException|EngineValidationException $e) {
            if (! $multi) {
                throw $e;
            }
            report($e);

            return $e;
        }
    }

    /**
     * The projects' tasks picked from the Engine's whole list, or null when
     * asking for each project costs less than that list's pages. A task
     * queued meanwhile moves the others to the next page, so each counts once.
     *
     * @param  array<string, Application>  $projects  by their Engine username
     * @param  array<string, int|string>  $query
     * @return array{0: list<array{array<string, mixed>, Application}>, 1: int}|null
     */
    private function serverWide(int $engineId, array $projects, array $query): ?array
    {
        $api = new TasksApi($this->engines->forEngine($engineId));
        $tasks = [];
        $page = 1;
        do {
            $result = $api->list($query + ['per_page' => self::ENGINE_PAGE, 'page' => $page]);
            if ($result['last_page'] * self::PAGE_COST > count($projects)) {
                return null;
            }
            foreach ($result['tasks'] as $task) {
                $project = $projects[Payload::string($task['username'] ?? null)] ?? null;
                if ($project !== null) {
                    $tasks[Payload::int($task['id'] ?? null) ?? 0] = [$task, $project];
                }
            }
            $page++;
        } while ($page <= $result['last_page']);

        return [array_values($tasks), count($tasks)];
    }

    /**
     * @param  array<string, Application>  $projects  by their Engine username
     * @param  array<string, int|string>  $query
     * @return array{0: list<array{array<string, mixed>, Application}>, 1: int}
     */
    private function oneByOne(int $engineId, array $projects, array $query, int $wanted): array
    {
        $tasks = [];
        $total = 0;
        foreach ($projects as $username => $project) {
            [$newest, $count] = $this->newest($engineId, $query + ['username' => (string) $username], $wanted);
            $total += $count;
            foreach ($newest as $task) {
                $tasks[] = [$task, $project];
            }
        }

        return [$tasks, $total];
    }

    /**
     * @param  list<array{task: array<string, mixed>, project: Application, engine_id: int}>  $tasks
     * @return list<array{task: array<string, mixed>, project: Application, engine_id: int}>
     */
    private static function newestFirst(array $tasks): array
    {
        usort($tasks, static fn (array $a, array $b): int => [
            Payload::string($b['task']['queued_at'] ?? ''),
            Payload::int($b['task']['id'] ?? null) ?? 0,
            $b['engine_id'],
        ] <=> [
            Payload::string($a['task']['queued_at'] ?? ''),
            Payload::int($a['task']['id'] ?? null) ?? 0,
            $a['engine_id'],
        ]);

        return $tasks;
    }

    /**
     * The page's rows; with more than one Engine a row's id names its Engine.
     *
     * @param  list<array{task: array<string, mixed>, project: Application, engine_id: int}>  $tasks
     * @return list<array<string, mixed>>
     */
    private static function rows(array $tasks, bool $multi): array
    {
        $rows = [];
        foreach ($tasks as $row) {
            $taskId = Payload::int($row['task']['id'] ?? null);
            $rows[] = TaskRow::present(
                $row['task'],
                $row['project'],
                $multi && $taskId !== null ? $row['engine_id'].':'.$taskId : null,
            );
        }

        return $rows;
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

        $log = TaskLog::read(
            new TasksApi($this->engines->forEngine($engineId)),
            $id,
            $taskId,
            $afterId,
            static fn (?string $username): bool => $username !== null && in_array($username, $usernames, true),
        );
        $log['lines'] = EngineText::logLinesForClient($log['lines']);

        return $log;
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
