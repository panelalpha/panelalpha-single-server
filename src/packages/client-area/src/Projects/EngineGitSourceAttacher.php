<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The plain attacher of the `GitSourceAttacher` seam: attach the git source to
 * an eligible project with `POST /projects/{u}/source`. A definite
 * `project_not_eligible` is a 422 with a user-safe message, a
 * `source_already_attached` answers the accepted state, and any other Engine
 * refusal bubbles, the busy 409 included ({@see ClassicOnboardingGitAttacher}
 * waits that one out).
 */
final class EngineGitSourceAttacher implements GitSourceAttacher
{
    /**
     * The old-style 422 when a classic project (or one that already runs an
     * application) cannot take a git source. The Engine's own text instructs the
     * API caller ("Create the project with `template: dind`"), which the CA must
     * never show.
     */
    public const CLASSIC_REFUSAL = 'This project cannot be deployed from git. Create a new project instead.';

    public function attach(Application $application, array $source, string $finishedType, string $failedType): GitSourceAttachResult
    {
        $taskId = null;

        try {
            $taskId = (new ProjectsApi($application->engine()))->attachSource($application->engineProject(), $source);
        } catch (EngineRequestException $e) {
            // A classic project or one that already runs an application: the
            // old-style 422 with a user-safe message, never the Engine's caller
            // instruction.
            if ($e->hasProblem('project_not_eligible')) {
                throw ValidationException::withMessages(['git_repo' => [self::CLASSIC_REFUSAL]]);
            }

            // The project already has the git source: a repeated
            // `POST /projects/deploy` answers the accepted state, so it never
            // writes a failed row or sends a notification.
            if ($e->hasProblem('source_already_attached')) {
                return GitSourceAttachResult::handled();
            }

            throw $e;
        }

        return GitSourceAttachResult::accepted($taskId);
    }

    /**
     * The plain `POST source` attacher keeps no onboarding state.
     */
    public function domainStepCreated(Application $application, ?string $sourceType): void
    {
        // Nothing to record: the classic-project replacement keeps the marker.
    }

    /**
     * Whether the Engine refused the attach only because the domain-step
     * project is still preparing (`ProjectRebuild::whileIdle`), so a
     * background retry can still succeed. Its definite 409 refusals
     * (`SourceAttacher::assertEligible`, core/app/Lib/Project/SourceAttacher.php:82-99)
     * carry a `problems[].code`; the busy ones do not
     * (`core/app/Exceptions/DeployBusyException.php`).
     */
    public static function isBusy(EngineRequestException $e): bool
    {
        return $e->engineStatus === 409 && ! $e->hasProblem('source_already_attached', 'project_not_eligible');
    }
}
