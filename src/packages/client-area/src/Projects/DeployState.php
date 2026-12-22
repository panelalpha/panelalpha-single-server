<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Jobs\Application\FollowFilesCreateJob;
use PanelAlpha\ClientArea\Jobs\Application\WatchDeployJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;

/**
 * A container project's deploys as the Engine reports them, in the Client
 * Area's vocabulary.
 *
 * The installation state (`async_status.installation`) comes from
 * the synced project first: the Engine records the outcome of the latest deploy
 * in `details.deployment_status` (`success|partial|failed`, `Jobs/DeployProject.php:184-208`,
 * `System/Project/Deployment/FailureRetention.php:31-39`) and sets
 * `details.deployed_before` when a deploy fails after one succeeded, so a failed
 * redeploy never undoes an install. Only a project whose install has not
 * succeeded (failed, or created within {@see self::INSTALL_WINDOW_SECONDS}
 * without an outcome) reads its newest deploy from the Engine, so the project
 * list stays one sync.
 *
 * The Engine's deploy statuses are `running|success|partial|failed|cancelled`
 * plus `unknown` for an older log that ends without a verdict
 * (`OpenApi/Schemas/DeployHistoryItemSchema.php:11`); the CA translates
 * `deployLogs.status.<status>` and treats `failed`/`cancelled` as failures
 * (`components/deploy/deployLogUi.js:11-13`). Its sources are
 * `git|hook|archive|rebuild|template`; the CA translates only
 * `deployLogs.source.git|files`.
 */
final class DeployState
{
    public const string STATUS_RUNNING = 'running';

    public const string STATUS_FINISHED = 'finished';

    public const string STATUS_FAILED = 'failed';

    public const string STATUS_CANCELLED = 'cancelled';

    public const string SOURCE_GIT = 'git';

    public const string SOURCE_FILES = 'files';

    /** The CA's `async_status.installation` values (`apis/Instances.js:235-243`). */
    public const string INSTALL_IN_PROGRESS = 'in_progress';

    public const string INSTALL_FINISHED = 'finished';

    public const string INSTALL_FAILED = 'failed';

    /**
     * How long after its creation a project without a recorded deploy outcome
     * may still be installing: the deploy watcher's wall-clock cap
     * (`WatchDeployJob::WALL_CLOCK_SECONDS`). An older project without one
     * never deployed through the Engine's pipeline and reads as not installing,
     * with no Engine call.
     */
    public const int INSTALL_WINDOW_SECONDS = 3600;

    /**
     * The Engine's outcome of a create deploy that waited for a files project's
     * archive when a later deploy brought it (`DeployLogger::WAITING_TAKEN_OVER`):
     * the install goes on in that deploy, nothing failed.
     */
    public const string WAITING_TAKEN_OVER = 'The project waited for its files, and a later deploy brought them.';

    /**
     * The Engine status of a create deploy that set a container project up and
     * waits for its files (`DeployLogger::STATUS_WAITING`): nothing runs and
     * nothing failed.
     */
    public const string ENGINE_WAITING = 'waiting';

    /**
     * How long after the panel handed the Engine a deploy a `waiting` create
     * deploy still reads as the install going on: the Engine lists the new
     * deploy only when it starts, a few seconds (up to ~30 s on a busy host)
     * after accepting it.
     */
    public const int ACCEPTED_SECONDS = 120;

    /**
     * How long the project list reuses a project's newest deploy: the list's
     * mirror is up to `client-area.sync_ttl` (15 s) old anyway, and one Engine
     * call per installing row made every poll slow on a busy Engine.
     */
    public const int LISTED_DEPLOY_SECONDS = 15;

    /**
     * The installation state of a non-staging project in the CA vocabulary
     * (`in_progress`, `finished`, `failed`), or null when it has none: a classic
     * project, a project still waiting for its files – a files-onboarding one,
     * or one whose create deploy waits on the Engine ({@see self::waitsForFiles()})
     * – or an older project without a recorded deploy outcome.
     *
     * `$listed`: the project list asks, and may reuse the newest deploy it read
     * a moment ago ({@see self::listedNewestDeploy()}); the single project and
     * every guard read it live.
     */
    public function installation(Application $application, bool $listed = false): ?string
    {
        $import = $application->wordpressImport;
        if ($import !== null) {
            return self::importInstallation($import);
        }
        $install = $application->wordpressInstall;
        if ($install !== null) {
            return self::wordPressInstallation($install);
        }
        if ($application->onboarding_files_at === null && FollowFilesCreateJob::following($application->id)) {
            return self::INSTALL_IN_PROGRESS;
        }
        if (! self::installsByDeploy($application)) {
            return null;
        }

        return $this->deployInstallation($application, $listed);
    }

    /**
     * A WordPress import fills the project on the Engine; the panel follows
     * it. A dead run (`stale`) reads as failed, so the CA offers its
     * quick-retry.
     */
    private static function importInstallation(WordPressImport $import): string
    {
        return match (true) {
            $import->status === WordPressImport::COMPLETED => self::INSTALL_FINISHED,
            in_array($import->status, [WordPressImport::FAILED, WordPressImport::CANCELLED], true), $import->isStale() => self::INSTALL_FAILED,
            default => self::INSTALL_IN_PROGRESS,
        };
    }

    /**
     * "Install WordPress" on a classic project is the panel's own job.
     */
    private static function wordPressInstallation(WordPressInstall $install): string
    {
        return match ($install->status) {
            WordPressInstall::FINISHED => self::INSTALL_FINISHED,
            WordPressInstall::FAILED => self::INSTALL_FAILED,
            default => self::INSTALL_IN_PROGRESS,
        };
    }

    /**
     * Whether the project installs through the Engine's deploys: a container
     * project not onboarded from files. A row the panel just asked the Engine
     * to create (`pending`, no synced payload yet) is read like a container
     * project. A files-onboarding project whose files domain step answered
     * before the Engine created it is installing (the Client Area waits for
     * this before it uploads; {@see self::installation()}).
     */
    private static function installsByDeploy(Application $application): bool
    {
        return $application->onboarding_files_at === null
            && ($application->isContainer() || $application->status === 'pending');
    }

    /**
     * The installation state from the synced deploy outcome, and from the
     * newest deploy while the install has not succeeded.
     *
     * A first deploy a reboot cut short is failed too, though only the
     * Engine's `app.status` says it ({@see RunState::firstDeployFailed()}). A
     * redeploy that failed after the install succeeded leaves it finished.
     * When the Engine does not answer, the synced outcome stands (best effort).
     */
    private function deployInstallation(Application $application, bool $listed): ?string
    {
        $details = Payload::object(($application->engine_payload ?? [])['details'] ?? null);
        $outcome = Payload::nullableString($details['deployment_status'] ?? null);
        if (in_array($outcome, ['success', 'partial'], true)) {
            return self::INSTALL_FINISHED;
        }

        $failed = $outcome === 'failed' || RunState::firstDeployFailed($application);
        if ($failed && ($details['deployed_before'] ?? null) === true) {
            return self::INSTALL_FINISHED;
        }
        if (! $failed && ! $this->mayStillInstall($application)) {
            return null;
        }

        try {
            $newest = $listed ? $this->listedNewestDeploy($application, $outcome, $failed) : $this->newestDeploy($application);
        } catch (EngineException $e) {
            report($e);

            return $failed ? self::INSTALL_FAILED : null;
        }

        return $this->newestDeployInstallation($application, $newest, $failed);
    }

    /**
     * The installation state the newest deploy shows. The archive's deploy
     * takes over a waiting create deploy, which the Engine closes as
     * cancelled at once; until the new deploy is listed (and the mirror has
     * its outcome) the install is still running. Nothing logged yet: a
     * project the panel just created is waiting for its create task to start
     * the deploy. Otherwise the mirror has not seen the outcome yet.
     *
     * @param  array<string, mixed>|null  $newest
     */
    private function newestDeployInstallation(Application $application, ?array $newest, bool $failed): ?string
    {
        $status = $newest === null ? null : Payload::nullableString($newest['status'] ?? null);
        if ($status === 'running') {
            return self::runningInstallation($newest, $failed);
        }
        if ($status === self::ENGINE_WAITING) {
            return self::waitingInstallation($application, $failed);
        }
        if ($newest !== null && self::waitingTakenOver($newest)) {
            return self::INSTALL_IN_PROGRESS;
        }
        if ($failed) {
            return self::INSTALL_FAILED;
        }
        if ($status === null) {
            return $application->status === 'pending' ? self::INSTALL_IN_PROGRESS : null;
        }

        return self::caStatus($status) === self::STATUS_FINISHED ? self::INSTALL_FINISHED : self::INSTALL_FAILED;
    }

    /**
     * The install, or a retry of a failed one, is running – unless the
     * running deploy waits for the project's files: that has no install the
     * panel can show or cancel.
     *
     * @param  array<string, mixed>|null  $newest
     */
    private static function runningInstallation(?array $newest, bool $failed): ?string
    {
        if ($newest !== null && self::waitsForFiles($newest)) {
            return $failed ? self::INSTALL_FAILED : null;
        }

        return self::INSTALL_IN_PROGRESS;
    }

    /**
     * The create deploy waits for the files. Right after the panel handed the
     * Engine the deploy that brings them, that deploy is not listed yet: the
     * install is going on. Otherwise there is no install the panel can show
     * or cancel, and it never reads as failed.
     */
    private static function waitingInstallation(Application $application, bool $failed): ?string
    {
        if (self::justAccepted($application)) {
            return self::INSTALL_IN_PROGRESS;
        }

        return $failed ? self::INSTALL_FAILED : null;
    }

    /**
     * Whether the panel handed the Engine a deploy a moment ago, which may not be listed yet ({@see self::ACCEPTED_SECONDS}).
     */
    private static function justAccepted(Application $application): bool
    {
        return Cache::has(self::acceptedKey($application->id));
    }

    /**
     * Whether the listed deploy only set the project up and waits for what it
     * deploys, with no deploy on its way: {@see self::ENGINE_WAITING}, or
     * `running` from an older Engine ({@see self::waitsForFiles()}).
     *
     * @param  array<string, mixed>  $deploy
     */
    public static function waitsForSource(Application $application, array $deploy): bool
    {
        return self::waitsForFiles($deploy)
            || (Payload::nullableString($deploy['status'] ?? null) === self::ENGINE_WAITING && ! self::justAccepted($application));
    }

    /** Refusal of a backup, restore or staging copy while {@see self::panelInstallRunning()}. */
    public const string INSTALLATION_IN_PROGRESS = 'The project is still being installed. Try again once the installation has finished.';

    /**
     * Whether the panel's own WordPress install or import of the project is
     * still running ({@see self::installation()}'s first two cases), read from
     * the panel's rows only. The project is `active` on the Engine meanwhile,
     * but its files and database are still being written: a backup taken then
     * holds the placeholder page and no database.
     */
    public function panelInstallRunning(Application $application): bool
    {
        $import = $application->wordpressImport;
        if ($import !== null) {
            return $import->status !== WordPressImport::COMPLETED
                && ! in_array($import->status, [WordPressImport::FAILED, WordPressImport::CANCELLED], true)
                && ! $import->isStale();
        }

        $install = $application->wordpressInstall;

        return $install !== null
            && ! in_array($install->status, [WordPressInstall::FINISHED, WordPressInstall::FAILED], true);
    }

    /**
     * A change the running install would undo is refused with 409: the install
     * writes WordPress's `siteurl`/`home` and site title from the project as it
     * began, so a domain change or site name sent meanwhile would be lost. A
     * project the Engine still creates (`pending`) is being installed too.
     *
     * @throws ValidationException
     */
    public function refuseWhileInstalling(Application $application, string $field): void
    {
        if ($application->status === 'pending' || $this->panelInstallRunning($application)) {
            throw ValidationException::withMessages([$field => [self::INSTALLATION_IN_PROGRESS]])->status(409);
        }
    }

    /**
     * Whether the project's install failed and nothing is retrying it – what the
     * old panel's `cannot_retry_installation` guard and staging refusal read.
     */
    public function installationFailed(Application $application): bool
    {
        return $this->installation($application) === self::INSTALL_FAILED;
    }

    /**
     * Whether the Engine lists a git deploy of the project that is running or
     * succeeded: the git onboarding the CA is already following. An Engine
     * failure bubbles: the attach the caller would make next needs it too.
     */
    public function hasGitInstall(Application $application): bool
    {
        foreach ((new ProjectsApi($application->engine()))->deploys($application->engineProject()) as $deploy) {
            if (Payload::nullableString($deploy['source'] ?? null) === 'git'
                && in_array(Payload::nullableString($deploy['status'] ?? null), ['running', 'success', 'partial'], true)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a git deploy the Engine lists for the project still runs.
     */
    public function hasRunningGitInstall(Application $application): bool
    {
        foreach ((new ProjectsApi($application->engine()))->deploys($application->engineProject()) as $deploy) {
            if (Payload::nullableString($deploy['source'] ?? null) === 'git'
                && Payload::nullableString($deploy['status'] ?? null) === 'running'
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Follow a deploy the Engine accepted: the watcher polls its task and log and
     * sends the CA notification it is given when it ends. After commit: a caller
     * that changes the row inside a transaction (the files onboarding clears its
     * marker with it) starts the watcher only once that is durable; outside a
     * transaction this dispatches now. `$sourceType` (`git`/`files`) names
     * what a kept task tail installed from.
     */
    public function follow(Application $application, ?int $taskId, DeployWatch $watch, string $sourceType): void
    {
        // The first accepted deploy ends the files onboarding, whichever route
        // started it: the marker only silences the Engine's waiting-for-files
        // create deploy of that window.
        if ($application->onboarding_files_at !== null || $application->onboarding_git_at !== null) {
            $application->forceFill(['onboarding_files_at' => null, 'onboarding_git_at' => null])->save();
        }

        self::holdPendingUntilDeployed($application);

        Cache::put(self::acceptedKey($application->id), true, now()->addSeconds(self::ACCEPTED_SECONDS));

        WatchDeployJob::dispatch(
            $application->id,
            $taskId,
            $watch->finishedType,
            $watch->failedType,
            archivePath: $watch->archivePath,
            sourceType: $sourceType,
        )->afterCommit();
    }

    /**
     * The domain step's empty project is already `active` on the Engine, but
     * its site answers only once the first deploy ends. The sync keeps the row
     * `pending` while the Engine runs that deploy's task.
     */
    private static function holdPendingUntilDeployed(Application $application): void
    {
        if ($application->status === 'active' && RunState::nothingDeployed($application)) {
            $application->forceFill(['status' => 'pending'])->save();
        }
    }

    /**
     * Whether the Engine runs a deploy of the project (its newest deploy is
     * `running`), so a second one is refused with 409. The create deploy that
     * waits for the archive of a project in files onboarding
     * (`DeployLogger::WAITING_FOR_FILES`) does not count. An Engine failure
     * bubbles: the deploy that follows needs the Engine too.
     */
    public function isDeployRunning(Application $application): bool
    {
        if ($application->onboarding_files_at !== null) {
            return false;
        }

        $newest = $this->newestDeploy($application);

        return $newest !== null
            && Payload::nullableString($newest['status'] ?? null) === 'running'
            && ! self::waitsForFiles($newest);
    }

    /** Whether the Engine lists a deploy of the project and its newest one has ended. */
    public function newestDeployEnded(Application $application): bool
    {
        $newest = $this->newestDeploy($application);

        return $newest !== null && Payload::nullableString($newest['status'] ?? null) !== 'running';
    }

    /**
     * Whether the deploy is a create the Engine ran in its request and left
     * `running` until the project's files arrive (`DeployLogger::WAITING_FOR_FILES`):
     * a template deploy no task ran. Every deploy the panel starts is a task, so
     * this is never an install the panel started.
     *
     * @param  array<string, mixed>  $deploy
     */
    public static function waitsForFiles(array $deploy): bool
    {
        return Payload::nullableString($deploy['source'] ?? null) === 'template'
            && Payload::int($deploy['task_id'] ?? null) === null;
    }

    /** The marker {@see self::follow()} leaves for a deploy the Engine accepted but may not list yet. */
    private static function acceptedKey(int $applicationId): string
    {
        return 'deploy-state:accepted:'.$applicationId;
    }

    /**
     * The create deploy that waited for the files, closed because a later deploy
     * brought them.
     *
     * @param  array<string, mixed>  $deploy
     */
    private static function waitingTakenOver(array $deploy): bool
    {
        return Payload::nullableString($deploy['source'] ?? null) === 'template'
            && Payload::nullableString($deploy['status'] ?? null) === 'cancelled'
            && Payload::nullableString($deploy['error'] ?? null) === self::WAITING_TAKEN_OVER;
    }

    /**
     * A project without a recorded outcome may still be installing only for a
     * while after the panel or the Engine created it.
     */
    private function mayStillInstall(Application $application): bool
    {
        if ($application->status === 'pending') {
            return true;
        }

        $created = $application->engine_created_at;

        return $created !== null && $created->greaterThan(now()->subSeconds(self::INSTALL_WINDOW_SECONDS));
    }

    /**
     * The project's newest kept deploy (the Engine lists them newest first).
     *
     * @return array<string, mixed>|null
     */
    private function newestDeploy(Application $application): ?array
    {
        foreach ((new ProjectsApi($application->engine()))->deploys($application->engineProject()) as $deploy) {
            return $deploy;
        }

        return null;
    }

    /**
     * The newest deploy for the project list, reused for
     * {@see self::LISTED_DEPLOY_SECONDS}. The key holds what the mirror says
     * about the install, so a synced outcome (the deploy failed, the row is no
     * longer `pending`) reads the Engine again at once; a deploy the panel just
     * handed the Engine ({@see self::follow()}) is read live, so a retry never
     * lists the failed deploy it replaced. An Engine failure is not kept.
     *
     * @return array<string, mixed>|null
     */
    private function listedNewestDeploy(Application $application, ?string $outcome, bool $failed): ?array
    {
        if (Cache::has(self::acceptedKey($application->id))) {
            return $this->newestDeploy($application);
        }

        $key = 'deploy-state:listed:'.$application->id.':'.$application->status.':'.($outcome ?? '').':'.($failed ? '1' : '0');
        $kept = Cache::remember($key, now()->addSeconds(self::LISTED_DEPLOY_SECONDS), fn (): array => ['deploy' => $this->newestDeploy($application)]);
        $deploy = is_array($kept) ? ($kept['deploy'] ?? null) : null;

        return is_array($deploy) ? Payload::object($deploy) : null;
    }

    /**
     * The CA status of an Engine deploy status. `success` and `partial` are a
     * finished deploy (a partial one carries its warning); `unknown` – a kept log
     * that ends without a verdict, i.e. a deploy whose process died – is a
     * failure, as the Engine closes such a deploy itself
     * (`DeployLogger::INTERRUPTED_MESSAGE`).
     */
    public static function caStatus(?string $engineStatus): string
    {
        return match ($engineStatus) {
            'running' => self::STATUS_RUNNING,
            'success', 'partial' => self::STATUS_FINISHED,
            'cancelled' => self::STATUS_CANCELLED,
            default => self::STATUS_FAILED,
        };
    }

    /**
     * The CA `source_type` of an Engine deploy source: a git deploy or a push
     * (`hook`) is `git`, an archive upload is `files`; a rebuild, a template or
     * an unnamed source deploys what the project already has, so it is the
     * project's own kind – `git` when the mirror has a repository, as the panel's
     * redeploy decides (`DeployService::sourceType()`).
     */
    public static function sourceType(Application $application, ?string $engineSource): string
    {
        return match ($engineSource) {
            'git', 'hook' => self::SOURCE_GIT,
            'archive' => self::SOURCE_FILES,
            default => $application->gitRepositoryUrl() !== null || $application->waitsForRepository() ? self::SOURCE_GIT : self::SOURCE_FILES,
        };
    }
}
