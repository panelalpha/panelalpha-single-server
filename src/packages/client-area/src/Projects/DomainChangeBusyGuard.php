<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\EngineClient\Api\TasksApi;

/**
 * A WordPress site's links follow its main domain only through the
 * search-replace the panel runs after the rename, and the Engine refuses that
 * write while a task runs on the project or its staging pair (a staging copy,
 * a push, a backup or restore, a deploy). The rename would still go through
 * and leave the site linking to a domain it no longer has, so it is refused
 * up front with the busy 409.
 */
final class DomainChangeBusyGuard
{
    /**
     * @throws ValidationException
     */
    public function refuseWhileBusy(Application $application): void
    {
        if ($application->type === Application::TYPE_WORDPRESS && $this->pairHasActiveTask($application)) {
            throw ValidationException::withMessages(['domain' => [EngineText::SAFE_REFUSAL]])->status(409);
        }
    }

    private function pairHasActiveTask(Application $application): bool
    {
        $tasks = new TasksApi($application->engine());
        foreach ($this->stagingPair($application) as $project) {
            if ($tasks->hasActiveTasksOf($project->engineProject())) {
                return true;
            }
        }

        return false;
    }

    /**
     * The project, its staging copies and, for a staging, its live project.
     *
     * @return list<Application>
     */
    private function stagingPair(Application $application): array
    {
        $live = $application->stagingOf;

        return [$application, ...$application->stagings()->get()->all(), ...($live === null ? [] : [$live])];
    }
}
