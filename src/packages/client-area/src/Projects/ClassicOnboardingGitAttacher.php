<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\Payload;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Jobs\Application\AttachGitSourceJob;
use PanelAlpha\ClientArea\Jobs\Application\ReplaceClassicOnboardingProjectJob;

/**
 * The classic-onboarding implementation of the `GitSourceAttacher` seam: the
 * CA's plain domain step creates a classic project, which the Engine cannot take
 * a git source for. The panel replaces it in the background
 * ({@see ReplaceClassicOnboardingProjectJob}) so the CA reads the accepted
 * answer and never the Engine's "Create the project with `template: dind`".
 *
 * An eligible project is delegated to the plain `POST source` attacher
 * ({@see EngineGitSourceAttacher}); a busy 409 (the domain-step project still
 * preparing) defers the attach to {@see AttachGitSourceJob}.
 */
final class ClassicOnboardingGitAttacher implements GitSourceAttacher
{
    public const NO_SUCH_BRANCH = 'The repository has no branch by that name.';

    public function __construct(private readonly EngineGitSourceAttacher $default) {}

    public function attach(Application $application, array $source, string $finishedType, string $failedType): GitSourceAttachResult
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        // A replacement is already swapping this project: the CA follows that
        // install, so a repeated deploy answers the same accepted state.
        if (ClassicOnboardingState::isReplacing($application)) {
            return GitSourceAttachResult::handled();
        }

        if (! ClassicOnboardingState::isUntouchedOnboardingProject($application)) {
            try {
                return $this->default->attach($application, $source, $finishedType, $failedType);
            } catch (EngineRequestException $e) {
                // Only the domain-step project, still preparing, is waited for. A
                // project that has deployed is busy with its own deploy: the
                // attach after it would be refused (`project_not_eligible`), so
                // the busy 409 is the answer, not a 200 with the old source.
                if (! EngineGitSourceAttacher::isBusy($e) || self::hasDeployed($application)) {
                    throw $e;
                }

                // The domain-step project is still preparing; wait in the
                // background so the CA never reads the Engine's busy 409.
                AttachGitSourceJob::dispatch($application->id, $source, $finishedType, $failedType);

                return GitSourceAttachResult::handled();
            }
        }

        // The swap deletes the classic project before it creates the git one,
        // so a repository or branch the Engine cannot read would leave the
        // client with no project and no domain. The Engine reads it first; the
        // classic project stays on a refusal.
        $this->assertEngineReadsSource($application, $source);

        // Mark the swap before the job runs, so a repeated deploy in between
        // answers the accepted state above instead of a second replacement.
        // Until the container project serves, the project is `pending`, not
        // `active` over an empty site; the sync keeps a pending row pending
        // while the Engine runs a task for it.
        $application->forceFill(['replacing_at' => now(), 'status' => 'pending'])->save();
        RefusedInstall::forget($application);
        ReplaceClassicOnboardingProjectJob::dispatch($application->id, $source, $finishedType, $failedType);

        return GitSourceAttachResult::handled();
    }

    /**
     * The Engine's `git ls-remote` of the source (`POST /source/refs`, as the
     * onboarding's repository test): a refusal is a 422 on `repo_url` in the
     * onboarding test's words, a branch the repository does not have a 422 on
     * `branch`. An Engine that cannot answer now does not stop the swap: the
     * job retries and reports.
     *
     * @param  array<string, mixed>  $source
     *
     * @throws ValidationException
     */
    private function assertEngineReadsSource(Application $application, array $source): void
    {
        $repo = Payload::string($source['git_repo'] ?? null);
        if ($repo === '') {
            return;
        }
        $token = Payload::nullableString($source['git_token'] ?? null);

        try {
            $refs = (new ProjectsApi($application->engine()))->sourceRefs($repo, $token);
        } catch (EngineValidationException $e) {
            throw ValidationException::withMessages(['repo_url' => [OnboardingService::refusalMessage($e, $token !== null && $token !== '')]]);
        } catch (EngineException) {
            return;
        }

        $branch = Payload::nullableString($source['git_branch'] ?? null);
        $branches = Payload::strings($refs['branches'] ?? null);
        if ($branch !== null && $branch !== '' && $branches !== [] && ! in_array($branch, $branches, true)) {
            throw ValidationException::withMessages(['branch' => [self::NO_SUCH_BRANCH]]);
        }
    }

    /**
     * Whether the Engine has recorded a deploy outcome for the project
     * (`details.deployment_status`, as {@see DeployState} reads it): the
     * domain-step project the busy wait is for has none until its first deploy.
     */
    private static function hasDeployed(Application $application): bool
    {
        $details = Payload::object(($application->engine_payload ?? [])['details'] ?? null);

        return Payload::nullableString($details['deployment_status'] ?? null) !== null;
    }

    /**
     * The plain domain step (no git/files `source_type`) creates a classic
     * project. Mark it so a later git deploy can tell it from a live project
     * and replace it; the files/git domain step keeps its own markers.
     */
    public function domainStepCreated(Application $application, ?string $sourceType): void
    {
        if (in_array($sourceType, ['git', 'files'], true)) {
            return;
        }

        $application->forceFill(['onboarding_at' => now()])->save();
    }
}
