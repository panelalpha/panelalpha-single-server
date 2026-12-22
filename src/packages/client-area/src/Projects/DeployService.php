<?php

namespace PanelAlpha\ClientArea\Projects;

use Closure;
use PanelAlpha\ClientArea\Support\DemoMode;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Api\TasksApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Jobs\Application\FollowFilesCreateJob;
use PanelAlpha\ClientArea\Provisioning\ProvisionWaiter;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\ProtectedProject;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Container-project deploys: redeploy from git or from an
 * uploaded archive.
 *
 * A redeploy is refused with 409 while the Engine runs another, validates
 * everything, asks the Engine for a 202 Task and only then follows the accepted
 * deploy (`DeployState::follow()`; the history is the Engine's).
 *
 * A files redeploy's `mode`: `overwrite` (the default) writes the archive over
 * the files of the same name and keeps the rest, `replace` makes `~/project`
 * the archive. An Engine before {@see EngineFeatures::ARCHIVE_IMPORT_MODE_SINCE}
 * always replaces, so no `mode` is sent to it and an `overwrite` is refused 422.
 * `skip` ({@see DeploySkip}) is refused 422 `deploy_skip_unsupported` for a
 * category the project's inspect does not announce as skippable.
 *
 * Deploy-log/deploy-cancel/rebuild are container (DinD) only on the Engine, so
 * every redeploy of a classic project is refused 422 up front.
 */
final class DeployService
{
    /** An archive upload while the Engine has a task of the project queued or running. */
    public const ENGINE_TASK_RUNNING = 'The project is busy with another task. Try again once it has finished.';

    public const PROJECT_SUSPENDED = 'This project is suspended.';

    /** The 409 of a redeploy while the project's first deploy runs. */
    public const FIRST_DEPLOY_RUNNING = 'The project\'s first deploy has not finished yet. Try again once it has.';

    private const NOTIFY_FINISHED = 'user.instance.redeploy_finished';

    private const NOTIFY_FAILED = 'user.instance.redeploy_failed';

    /** An Engine without the archive mode always replaces `~/project`: it cannot keep the files the caller asked to keep. */
    public const OVERWRITE_UNSUPPORTED = 'This server cannot keep the project\'s other files: an uploaded version replaces them, and every file the archive does not carry is removed. Send mode replace, or leave mode out.';

    private const ARCHIVE_RETRY_REFUSED = 'This project deploys from an uploaded archive, and that archive is deleted when its deploy ends. Upload the archive again to retry.';

    /** The Engine's refusal of a git action on a checkout that is not there. */
    private const NO_CHECKOUT = 'No git repository at path';

    public function __construct(
        private readonly DeployState $state,
        private readonly WordPressInstallService $wordpressInstalls,
        private readonly ProjectSourceReport $sourceReport,
        private readonly ApplicationSynchronizer $synchronizer,
    ) {}

    /**
     * A files redeploy also answers `mode`: how the Engine writes the archive
     * (`replace` on an Engine without the choice).
     *
     * @param  array<string, mixed>  $params  validated RedeployRequest body
     * @return array{deploy_log_id: null, target_id: int, mode?: string}
     *
     * @throws ValidationException  unsupported source / missing input / wrong kind
     * @throws EngineRequestException 409 while another deploy runs (bubbles through)
     */
    public function redeploy(Application $viewed, array $params): array
    {
        $target = $this->mirrorIfFirstDeployEnded($this->resolveTarget($viewed, (bool) ($params['deploy_staging'] ?? false)));

        return $this->underDeployLock($target, fn (): array => $this->redeployTarget($target, $params));
    }

    /**
     * The running-deploy check reads the Engine, so two redeploys at once would
     * both pass it and deploy the same staged archive twice: the second one is
     * refused as if the first were already running.
     *
     * @param  Closure(): array{deploy_log_id: null, target_id: int, mode?: string}  $redeploy
     * @return array{deploy_log_id: null, target_id: int, mode?: string}
     *
     * @throws EngineRequestException 409 while another deploy of the project starts
     */
    private function underDeployLock(Application $target, Closure $redeploy): array
    {
        $lock = Cache::lock(OnboardingDeployService::deployLockKey($target->id), OnboardingDeployService::deployLockSeconds());
        if (! $lock->get()) {
            throw new EngineRequestException(409, 'A deploy of this project is already running.');
        }

        try {
            return $redeploy();
        } finally {
            $lock->release();
        }
    }

    /**
     * {@see redeploy()} under the project's deploy lock.
     *
     * @param  array<string, mixed>  $params
     * @return array{deploy_log_id: null, target_id: int, mode?: string}
     */
    private function redeployTarget(Application $target, array $params): array
    {
        $source = $this->assertRedeployable($target, $params);

        // Validate the source-specific input before touching the Engine.
        $archive = null;
        if ($source === DeployState::SOURCE_GIT) {
            $params['branch'] = $this->requiredBranch($target, $params);
        } else {
            $archive = $this->archivePath($params);
            RefusedArchives::assertDeployable($target, $archive);
        }

        $api = new ProjectsApi($target->engine());
        [$skip, $mode] = $this->redeployOptions($api, $target, $params, $archive);
        $response = $this->startRedeploy($api, $target, $source, $params, $skip, $archive, $mode);

        // The Engine accepted (2xx/202): only now is there a deploy to follow.
        // The Source card and the alert must show it as running, not the cached
        // answer of before.
        ProjectSourceReport::forget($target);
        $this->state->follow($target, $this->taskIdOf($response), new DeployWatch(self::NOTIFY_FINISHED, self::NOTIFY_FAILED, $archive), $source);

        return self::redeployResult($target, $archive, $mode);
    }

    /**
     * The refusals of a redeploy, before any input is read; the project's
     * deploy source when it may redeploy.
     *
     * A suspended project is not built: the Engine accepted the rebuild, ran
     * it beside the suspension page and reported the 503 as the application's
     * fault. A project whose classic onboarding project is being replaced by
     * the git one, or that the panel created and the Engine has not described
     * yet, has its first deploy starting: the same 409 as a running deploy,
     * not "only for container projects". A project the Engine is still
     * creating can be mirrored before its payload names the container: the
     * reason is the running first deploy too.
     *
     * The Engine's archive deploy (`deploy-archive`) is Dind-only and
     * `rebuild` ignores `zip_path` for a classic project, so neither the git
     * porcelain nor a files archive can deploy a classic project; it is
     * refused up front. A git project never deploys an archive.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException|EngineRequestException|AccessDeniedHttpException
     */
    private function assertRedeployable(Application $target, array $params): string
    {
        if ($target->status === 'suspended') {
            throw new AccessDeniedHttpException(self::PROJECT_SUSPENDED);
        }
        if (ClassicOnboardingState::isReplacing($target) || ($target->status === 'pending' && ! $target->isMirrored())) {
            throw new EngineRequestException(409, 'A deploy of this project is already running.');
        }
        if ($target->status === 'pending' && ! $target->isContainer()) {
            throw new EngineRequestException(409, self::FIRST_DEPLOY_RUNNING);
        }
        $this->assertContainer($target);
        $source = $this->sourceType($target);
        if ($source === DeployState::SOURCE_GIT && trim(Payload::string($params['remote_filepath'] ?? null)) !== '') {
            throw ValidationException::withMessages(['remote_filepath' => [self::GIT_PROJECT_ARCHIVE]]);
        }

        $this->assertNotRunning($target);

        return $source;
    }

    /**
     * The Engine steps to skip and, for a files redeploy, the archive mode.
     * A refusal comes before any Engine call, so the staged archive has no
     * deploy and is deleted.
     *
     * @param  array<string, mixed>  $params
     * @return array{0: list<string>, 1: string|null}
     *
     * @throws ValidationException
     */
    private function redeployOptions(ProjectsApi $api, Application $target, array $params, ?string $archive): array
    {
        try {
            $skip = $this->engineSkip($target, $params);

            return [$skip, $archive !== null ? $this->archiveMode($api, $params) : null];
        } catch (ValidationException $e) {
            StagedArchive::delete($target, $archive);

            throw $e;
        }
    }

    /**
     * The Engine redeploy: a git pull or branch switch, or a rebuild from the
     * archive. No 202 means no deploy task, so nothing else will delete the
     * staged archive.
     *
     * @param  array<string, mixed>  $params
     * @param  list<string>  $skip
     *
     * @throws EngineValidationException|EngineException
     */
    private function startRedeploy(ProjectsApi $api, Application $target, string $source, array $params, array $skip, ?string $archive, ?string $mode): Response
    {
        try {
            return $source === DeployState::SOURCE_GIT
                ? $this->gitRedeploy($api, $target, $params, $skip)
                : $api->rebuild($target->engineProject(), array_filter(['zip_path' => $archive, 'mode' => $mode], static fn (?string $value): bool => $value !== null), $skip);
        } catch (EngineValidationException|EngineException $e) {
            $this->deleteStagedArchiveIfNoTask($target, $archive, $e);

            throw $e instanceof EngineValidationException ? $e->withFieldsRenamed(self::requestField(...)) : $e;
        }
    }

    /** The redeploy request's name of an Engine field. */
    private static function requestField(string $field): string
    {
        return $field === 'zip_path' ? 'remote_filepath' : $field;
    }

    /**
     * The CA stores `deploy_log_id` and never reads it
     * (`GitRedeployModal.vue:611`, `FilesUploadVersionModal.vue:524`).
     *
     * @return array{deploy_log_id: null, target_id: int, mode?: string}
     */
    private static function redeployResult(Application $target, ?string $archive, ?string $mode): array
    {
        $result = ['deploy_log_id' => null, 'target_id' => $target->id];
        if ($archive !== null) {
            $result['mode'] = $mode ?? ProjectsApi::ARCHIVE_MODE_REPLACE;
        }

        return $result;
    }

    /**
     * Retry a failed deploy of a container project: pull its repository
     * again (old InstanceController::retryInstall). Only a project whose last
     * deploy failed may retry, and the CA waits for an `installation_*`
     * notification, not `redeploy_*`.
     *
     * A project installed from an archive asks for the archive on every
     * retry: the deploy watcher deletes it when its deploy ends, and a rebuild
     * would deploy the Engine's placeholder as a finished install.
     * `$clientAreaRetry`: the Client Area re-clones a missing checkout; the
     * Admin Area keeps the pull.
     *
     * @return Application the application, whose latest deploy can be followed
     *
     * @throws ValidationException when the project is not a container, its
     *                             installation did not fail (old `cannot_retry_installation`),
     *                             or it was installed from an archive
     * @throws EngineRequestException 409 while another deploy runs
     */
    public function retryInstall(Application $application, bool $clientAreaRetry = false): Application
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        $application = $this->mirrorIfFirstDeployEnded($application);
        if ($application->wordpressInstall !== null) {
            return $this->retryWordPressInstall($application);
        }

        $this->assertInstallRetryable($application);
        $response = $this->pullInstall($application, $clientAreaRetry);
        $this->state->follow(
            $application,
            $this->taskIdOf($response),
            new DeployWatch('user.instance.installation_finished', 'user.instance.installation_failed'),
            DeployState::SOURCE_GIT,
        );

        return $application;
    }

    /**
     * "Install WordPress" on a classic project is the panel's own job: a
     * failed one re-runs with its recorded form. When the Engine's own first
     * deploy failed (e.g. cut by a reboot), the install has nothing to
     * install into: the deploy runs again first and the install waits for it
     * (`InstallWordPressJob::waitForCreate()`).
     *
     * @throws ValidationException old custom_validation.cannot_retry_installation text, key 0
     */
    private function retryWordPressInstall(Application $application): Application
    {
        RefusedInstall::refuseRetry($application->wordpressInstall);
        if ($this->wordpressInstalls->retryable($application) && FirstDeploy::failure($application) !== null) {
            $this->assertNotRunning($application);
            (new ProjectsApi($application->engine()))->rebuild($application->engineProject());
        }
        if (! $this->wordpressInstalls->retry($application)) {
            throw ValidationException::withMessages(['Cannot retry installation on this instance.']);
        }

        return $application;
    }

    /**
     * The refusals of an install retry.
     *
     * The Engine has no `async_status.installation`; the project's deploy
     * outcome decides, as the presenter shows it: a failed redeploy after a
     * successful install never counts, and a cancelled install is a failed
     * one (old custom_validation.cannot_retry_installation text, key 0).
     *
     * @throws ValidationException
     */
    private function assertInstallRetryable(Application $application): void
    {
        $this->assertContainer($application);
        $this->assertNotRunning($application);
        if (! $this->state->installationFailed($application)) {
            throw ValidationException::withMessages(['Cannot retry installation on this instance.']);
        }

        if ($this->sourceType($application) === DeployState::SOURCE_FILES) {
            throw ValidationException::withMessages(['archive' => [self::ARCHIVE_RETRY_REFUSED]]);
        }
    }

    /**
     * Pull the checkout first (follow-after-accept).
     */
    private function pullInstall(Application $application, bool $clientAreaRetry): Response
    {
        $api = new ProjectsApi($application->engine());

        return $clientAreaRetry ? $this->gitRetry($api, $application) : $api->gitPull($application->engineProject());
    }

    /**
     * Pull, or rebuild (a fresh clone) when a failed first deploy left no checkout.
     *
     * @throws EngineValidationException|EngineRequestException a refusal that is
     *                                                          not the missing checkout
     */
    private function gitRetry(ProjectsApi $api, Application $application): Response
    {
        try {
            return $api->gitPull($application->engineProject());
        } catch (EngineValidationException $e) {
            if (! str_contains($e->getMessage(), self::NO_CHECKOUT)) {
                throw $e;
            }

            return $api->rebuild($application->engineProject());
        }
    }

    /**
     * Stage an uploaded archive in the project's application directory and
     * return the home-relative path the redeploy accepts (old
     * RedeployController::upload). The CA posts the raw body with `?filename=`;
     * the Engine confines the write to home.
     *
     * @param  array<string, mixed>  $params
     * @param  resource|string  $contents  the raw request body stream
     * @param  int|null  $timeout  per-call Engine HTTP timeout; defaults to
     *                             EngineClient::LONG_TIMEOUT_SECONDS (a large
     *                             archive over a slow link)
     * @return array{remote_filepath: string}
     */
    public function uploadArchive(Application $viewed, array $params, $contents, ?int $timeout = EngineClient::LONG_TIMEOUT_SECONDS): array
    {
        $target = $this->resolveTarget($viewed, (bool) ($params['deploy_staging'] ?? false));
        // The archive only feeds a redeploy (`rebuild`), which the Engine refuses
        // on a protected project: refuse before staging it.
        ProtectedProject::refuse($target->engineProject());
        $dir = $this->archiveUploadDir($target);
        $filename = self::archiveFilename($params);

        // A demo panel uploads nothing: its refusal is no refused upload the
        // next deploy of the path must be stopped for.
        DemoMode::refuse();

        // A busy project says nothing about the archive: an earlier upload of
        // the name stays deployable.
        $this->assertNotRunning($target);
        $this->assertNoEngineTask($target);

        // Until the Engine stores this upload, the path holds what an earlier
        // upload of the name left there: no deploy may read it meanwhile.
        RefusedArchives::remember($target, $dir.'/'.$filename);
        self::assertArchiveContents($filename, $contents);

        $this->storeArchive($target, $dir, $filename, $contents, $timeout);
        RefusedArchives::forget($target, $dir.'/'.$filename);

        return ['remote_filepath' => $dir.'/'.$filename];
    }

    /**
     * The directory an archive deploy reads the upload from.
     *
     * A files project the Engine is still creating names no directory yet. A
     * classic project (the Engine's archive deploy is Dind-only) or a project
     * with no application directory has none the Engine's archive deploy can
     * read, so it is refused before anything is written. A git project
     * deploys its branch and never reads an archive.
     *
     * @throws EngineRequestException|ValidationException
     */
    private function archiveUploadDir(Application $target): string
    {
        $dir = $target->archiveUploadDir();
        if ($dir === null && ($target->status === 'pending' || FollowFilesCreateJob::following($target->id))) {
            throw new EngineRequestException(409, ProvisionWaiter::STILL_CREATING);
        }
        if ($dir === null) {
            throw ValidationException::withMessages([
                'filename' => ['This project has no directory an archive deploy can read.'],
            ]);
        }
        if ($this->sourceType($target) === DeployState::SOURCE_GIT) {
            throw ValidationException::withMessages(['filename' => [self::GIT_PROJECT_ARCHIVE]]);
        }

        return $dir;
    }

    /**
     * The upload's file name. A `"` or a control character cannot travel in
     * the multipart file name: the Engine would store a truncated name.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private static function archiveFilename(array $params): string
    {
        $filename = basename(str_replace('\\', '/', Payload::string($params['filename'] ?? null)));
        if (preg_match(self::NAME_REFUSED, $filename) === 1) {
            throw ValidationException::withMessages([
                'filename' => ['The filename field format is invalid.'],
            ]);
        }
        if (! self::isAllowedArchiveName($filename)) {
            throw ValidationException::withMessages([
                'filename' => [self::ONLY_ARCHIVES],
            ]);
        }

        return $filename;
    }

    /**
     * Writes the archive into the project's directory on the Engine. The
     * folder usually exists already; a failure to create it is reported and
     * the upload tells whether anything else went wrong.
     *
     * @param  resource|string  $contents
     */
    private function storeArchive(Application $target, string $dir, string $filename, $contents, ?int $timeout): void
    {
        $client = $target->engine();
        if ($timeout !== null) {
            $client = $client->withTimeout($timeout);
        }
        $api = new ProjectsApi($client);

        try {
            $api->mkdir($target->engineProject(), $dir);
        } catch (EngineException $e) {
            report($e);
        }

        $api->uploadFile($target->engineProject(), $dir, $contents, $filename);
    }

    /**
     * Delete a staged archive after an Engine refusal that left no task. Public
     * so the onboarding deploy can reuse it. A failed delete must
     * not hide the Engine's refusal.
     */
    public function deleteStagedArchiveIfNoTask(Application $application, ?string $archive, EngineValidationException|EngineException $e): void
    {
        if ($this->refusedWithoutTask($e)) {
            StagedArchive::delete($application, $archive);
        }
    }

    /**
     * Delete the archive a client uploaded to the project's staging folder when
     * the panel's own validation refuses the deploy that would have used it:
     * the Engine never saw that deploy, so nothing else would delete it before
     * the next deploy or the project's deletion.
     *
     * Only a path inside the project's archive upload directory is touched; a
     * malformed or foreign path is ignored (the deploy would have refused it too),
     * so a validation failure can never become an arbitrary `files/remove`.
     *
     * @param  mixed  $paths  the raw `remote_filepath` input (a string or a list)
     */
    public function discardRefusedArchive(Application $application, mixed $paths): void
    {
        $dir = $application->archiveUploadDir();
        if ($dir === null) {
            return;
        }

        foreach ($this->candidateArchives($paths, $dir) as $archive) {
            StagedArchive::delete($application, $archive);
        }
    }

    /**
     * The candidate paths of the raw input that live inside the upload directory.
     *
     * @return list<string>
     */
    private function candidateArchives(mixed $paths, string $dir): array
    {
        $values = is_array($paths) ? array_values($paths) : [$paths];
        $archives = [];
        foreach ($values as $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }
            if (str_contains($value, '..') || str_contains($value, "\0")) {
                continue;
            }
            if (! str_starts_with($value, $dir.'/')) {
                continue;
            }
            $archives[] = $value;
        }

        return array_values(array_unique($archives));
    }

    /**
     * Whether the Engine refused the request before creating a task: a 422 (the
     * CA's validation error) or another 4xx. A 5xx or a connection error is not
     * proof that no task started, so the archive is left for the watcher.
     */
    private function refusedWithoutTask(EngineValidationException|EngineException $e): bool
    {
        if ($e instanceof EngineValidationException) {
            return true;
        }

        // A 409 is the project busy with another operation, which may be the
        // deploy of this very archive (a double click, two tabs, a retry): the
        // refused request has no task, but the running one still reads it.
        return $e instanceof EngineRequestException
            && $e->engineStatus >= 400
            && $e->engineStatus < 500
            && $e->engineStatus !== 409;
    }

    /**
     * A deploy targeting the staging project of a live one when `deploy_staging`
     * is set, else the project itself (old RedeployStoreRequest::resolveTarget).
     */
    private function resolveTarget(Application $viewed, bool $deployStaging): Application
    {
        if ($viewed->isStaging() || ! $deployStaging) {
            return $viewed;
        }

        $newest = $viewed->stagings()->orderByDesc('id')->first();
        if ($newest === null) {
            throw ValidationException::withMessages([
                'deploy_staging' => ['There is no staging project to deploy to.'],
            ]);
        }

        return $newest;
    }

    /**
     * Which kind of source the project deploys from: `git` when the Engine
     * mirror has a repository, else `files`.
     */
    private function sourceType(Application $app): string
    {
        return $app->gitRepositoryUrl() !== null ? DeployState::SOURCE_GIT : DeployState::SOURCE_FILES;
    }

    /**
     * A git redeploy: switch branch (which itself pulls + rebuilds) when the
     * requested branch differs, else pull the current one (old
     * RedeployInstance::applyGitRedeploy).
     *
     * @param  array<string, mixed>  $params
     * @param  list<string>  $skip  Engine step names to skip
     */
    private function gitRedeploy(ProjectsApi $api, Application $target, array $params, array $skip): \Illuminate\Http\Client\Response
    {
        $branch = Payload::string($params['branch'] ?? null);

        if ($target->gitBranch() !== null && $branch !== $target->gitBranch()) {
            return $api->gitChangeBranch($target->engineProject(), $branch, null, $skip);
        }

        $strategy = Payload::nullableString($params['strategy'] ?? null);

        return $api->gitPull($target->engineProject(), $strategy === null ? [] : ['strategy' => $strategy], $skip);
    }

    /**
     * The `mode` a files redeploy sends the Engine: the one asked for, else
     * `overwrite`, the old panel's default for "Upload new version" (the files
     * the archive does not carry are kept). Null on an Engine without the
     * choice, which always replaces; asking it to overwrite is refused, since
     * the deploy would remove the files the caller asked to keep.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function archiveMode(ProjectsApi $api, array $params): ?string
    {
        $requested = Payload::nullableString($params['mode'] ?? null);
        if ($api->choosesArchiveMode()) {
            return $requested ?? ProjectsApi::ARCHIVE_MODE_OVERWRITE;
        }
        if ($requested === ProjectsApi::ARCHIVE_MODE_OVERWRITE) {
            throw ValidationException::withMessages(['mode' => [self::OVERWRITE_UNSUPPORTED]]);
        }

        return null;
    }

    /**
     * The Engine `skip` list for the requested panel categories; empty when
     * nothing is skipped. A category the target does not announce as skippable
     * is a 422 `deploy_skip_unsupported`.
     *
     * @param  array<string, mixed>  $params
     * @return list<string>
     *
     * @throws ValidationException
     */
    private function engineSkip(Application $target, array $params): array
    {
        $requested = array_values(array_unique(Payload::strings($params['skip'] ?? null)));
        if ($requested === []) {
            return [];
        }

        $steps = Payload::object(Payload::object($this->sourceReport->fresh($target))['deploy_steps'] ?? null);
        $unsupported = array_values(array_filter(
            $requested,
            static fn (string $category): bool => (Payload::object($steps[$category] ?? null)['skippable'] ?? false) !== true,
        ));
        if ($unsupported !== []) {
            $message = 'This project cannot skip: '.implode(', ', $unsupported).'.';

            $exception = ValidationException::withMessages(['skip' => [$message]]);
            // The CA reads `error_code` (Api.getErrorCode).
            $exception->response = response()->json([
                'message' => $message,
                'errors' => ['skip' => [$message]],
                'error_code' => 'deploy_skip_unsupported',
            ], 422);

            throw $exception;
        }

        return DeploySkip::toEngine($requested);
    }

    /**
     * The 202 Task id, when the Engine answered with one (0.0 when absent).
     *
     * @param  \Illuminate\Http\Client\Response  $response
     */
    private function taskIdOf($response): ?int
    {
        return Payload::int($response->json('data.id'));
    }

    /**
     * The branch to redeploy: the one sent, else the one the project deploys from.
     *
     * @param  array<string, mixed>  $params
     */
    private function requiredBranch(Application $target, array $params): string
    {
        $branch = trim(Payload::string($params['branch'] ?? null));
        if ($branch === '') {
            $branch = trim($target->gitBranch() ?? '');
        }
        if ($branch === '') {
            throw ValidationException::withMessages([
                'branch' => ['A branch is required to redeploy from git.'],
            ]);
        }

        return $branch;
    }

    /**
     * The home-relative archive path a files redeploy uses, validated before it
     * reaches the Engine (which re-checks with realpath).
     *
     * @param  array<string, mixed>  $params
     */
    private function archivePath(array $params): string
    {
        $archive = Payload::string($params['remote_filepath'] ?? null);
        if (trim($archive) === '') {
            throw ValidationException::withMessages([
                'remote_filepath' => ['An uploaded archive path is required to redeploy from files.'],
            ]);
        }

        if ($this->pathEscapesHome($archive)) {
            throw ValidationException::withMessages([
                'remote_filepath' => ['The archive path is invalid.'],
            ]);
        }

        if (! self::isAllowedArchiveName(basename($archive))) {
            throw ValidationException::withMessages([
                'remote_filepath' => [self::ONLY_ARCHIVES],
            ]);
        }

        return $archive;
    }

    public const ONLY_ARCHIVES = 'Only .zip and .tar.gz archives are supported.';

    /** An archive for a project that deploys from git, which no deploy of it reads. */
    public const GIT_PROJECT_ARCHIVE = 'This project deploys from its git repository, so an archive is not used. Push the files to the repository and redeploy the branch.';

    public const EMPTY_ARCHIVE = 'The uploaded archive is empty. Send the archive as the request body.';

    public const NOT_AN_ARCHIVE = 'The uploaded file is not a valid %s archive.';

    /**
     * Refuse an empty body or a file whose first bytes are not those of the
     * archive type its name claims, which would fail the redeploy with the
     * extractor's raw output. A resource is rewound for the upload that follows.
     *
     * @param  resource|string  $contents
     */
    public static function assertArchiveContents(string $filename, $contents): void
    {
        $head = '';
        if (is_resource($contents)) {
            $head = (string) fread($contents, 2);
            rewind($contents);
        } elseif (is_string($contents)) {
            $head = substr($contents, 0, 2);
        }

        if ($head === '') {
            throw ValidationException::withMessages(['filename' => [self::EMPTY_ARCHIVE]]);
        }

        // Every zip record starts with "PK"; a gzip stream with 1f 8b.
        $zip = str_ends_with(strtolower($filename), '.zip');
        $valid = str_starts_with($head, $zip ? 'PK' : "\x1f\x8b");
        if (! $valid) {
            throw ValidationException::withMessages([
                'filename' => [sprintf(self::NOT_AN_ARCHIVE, $zip ? '.zip' : '.tar.gz')],
            ]);
        }
    }

    /**
     * Only the archive types the Engine can deploy (old FilesArchive): `.zip`, and `.tar.gz` with its short
     * form `.tgz`, which the Engine unpacks the same way (`UploadedArchive::formatOf()`).
     */
    public static function isAllowedArchiveName(string $filename): bool
    {
        $base = strtolower($filename);
        if ($base === '' || str_contains($base, '..')) {
            return false;
        }

        return str_ends_with($base, '.zip') || str_ends_with($base, '.tar.gz') || str_ends_with($base, '.tgz');
    }

    /**
     * Reject paths that try to leave the project home before the Engine ever
     * sees them (the Engine re-checks with realpath).
     */
    private function pathEscapesHome(string $path): bool
    {
        if (str_contains($path, '..') || str_contains($path, "\0")) {
            return true;
        }

        // Every name the archive upload stores (spaces, brackets, accents) is
        // accepted back here. The Engine re-checks it.
        return str_contains($path, '\\') || preg_match(self::NAME_REFUSED, $path) === 1;
    }

    /** What an archive name or path may not hold: a `"` (the multipart file name ends there) or a control character. */
    private const NAME_REFUSED = '~["\x00-\x1F\x7F]~';

    /**
     * Deploy-log/deploy-cancel/rebuild are container-only on the Engine; refuse
     * a classic project here instead of retrying a 403.
     */
    private function assertContainer(Application $application): void
    {
        if (! $application->isContainer()) {
            throw ValidationException::withMessages([
                'deploy' => ['Deploys are only available for container projects.'],
            ]);
        }
    }

    /**
     * A row the panel created reads `pending` until a sync mirrors it, and a deploy of it is refused meanwhile as the
     * first one starting. A first deploy that ended before that sync (an Engine restart cut it: "Deploy again to
     * retry") is mirrored here, as the sync would mirror it, so the retry it asks for is not refused as running.
     */
    private function mirrorIfFirstDeployEnded(Application $application): Application
    {
        if ($application->status !== 'pending' || $application->isMirrored() || ClassicOnboardingState::isReplacing($application)) {
            return $application;
        }
        if (! $this->state->newestDeployEnded($application) || $this->engineHasTask($application)) {
            return $application;
        }

        $project = (new ProjectsApi($application->engine()))->show($application->engineProject());

        return $this->synchronizer->mirror($application->engine_id, $project) ?? $application->refresh();
    }

    /**
     * 409 while the Engine has a task of the project queued or running: a
     * rebuild, deploy or restore replaces `project/` when it runs, so an archive
     * written meanwhile would be lost. A project still waiting for its first
     * files ({@see DeployState::isDeployRunning()}) is not held back.
     */
    private function assertNoEngineTask(Application $target): void
    {
        if ($target->onboarding_files_at !== null) {
            return;
        }

        if ($this->engineHasTask($target)) {
            throw new EngineRequestException(409, self::ENGINE_TASK_RUNNING);
        }
    }

    private function engineHasTask(Application $application): bool
    {
        $active = (new TasksApi($application->engine()))->list([
            'username' => (string) $application->engine_username,
            'status' => 'active',
            'scope' => 'all',
            'per_page' => 1,
        ]);

        return $active['total'] > 0 || $active['tasks'] !== [];
    }

    /**
     * 409 while the Engine runs another deploy of the project, as in the old
     * panel; deploys started outside the panel count too.
     */
    private function assertNotRunning(Application $target): void
    {
        if ($this->state->isDeployRunning($target)) {
            throw new EngineRequestException(409, 'A deploy of this project is already running.');
        }
    }
}
