<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * One page of the Tasks view (`GET /api/community/tasks`) for the signed-in
 * user: rows of {@see \PanelAlpha\ClientArea\Tasks\TaskRow}, newest first,
 * and the paging. The controller's default is
 * {@see \PanelAlpha\ClientArea\Tasks\ProjectTaskList} (the tasks of the
 * user's own projects); the Community panel lists its Engine's whole list.
 */
interface TaskList
{
    /**
     * @param  array<string, int|string>  $filters  `page`, `per_page`, `status`, `action` (only the present keys)
     * @param  Application|null  $project  only this project's tasks (one the user sees)
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    public function page(Authenticatable $user, array $filters, ?Application $project = null): array;

    /**
     * One page of the log of a task of this list (`id` as its row has it),
     * after the log line `$afterId` ({@see \PanelAlpha\ClientArea\Tasks\TaskLog}).
     *
     * @return array{id: string, status: string|null, lines: list<array<string, mixed>>, next_after_id: int}
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException for a task the list would not show the user
     */
    public function logs(Authenticatable $user, string $id, int $afterId = 0): array;
}
