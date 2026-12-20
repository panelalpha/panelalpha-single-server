<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\StagingRetrier;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\ClientArea\Jobs\Application\WatchStagingJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;

/**
 * The Engine has no "restage into the existing project" call, so the panel
 * removes the failed project and creates it again under the **same** username
 * and, where the Engine can serve it, the same domain. Delete and re-create
 * loses nothing.
 */
final class DeleteAndRecreateStagingRetrier implements StagingRetrier
{
    public function __construct(
        private readonly ApplicationSynchronizer $synchronizer,
        private readonly StagingDomainRule $domainRule,
    ) {}

    /**
     * Destroying the destination account is a synchronous Engine teardown
     * like the project delete: it must not be cut off by the default 30 s
     * client timeout.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    public function retry(Application $parent, Application $staging, array $params): Application
    {
        $requested = $this->assertRetryable($parent, $staging, $params);
        try {
            (new ProjectsApi($parent->engine()->withTimeout(EngineClient::LONG_TIMEOUT_SECONDS)))
                ->delete($staging->engineProject());
        } catch (EngineRequestException $e) {
            self::rethrowUnlessGone($e);
        }

        $created = (new ProjectsApi($parent->engine()))->createStaging($parent->engineProject(), self::engineParams($staging, $requested));
        $application = $this->synchronizer->mirror($parent->engine_id, $created['project']);
        if ($application === null) {
            throw new EngineRequestException(502, 'The Engine did not return the staging project.');
        }

        self::markCreating($parent, $staging, $application);
        // A retry re-creates the project, so the CA gets the same watcher as a
        // fresh staging.
        WatchStagingJob::dispatch($application->id, $created['task_id'] ?? 0, startedAt: (int) $application->staging_creating_at?->getTimestamp(), parentId: $parent->id, stagingUsername: (string) $application->engine_username)->onConnection('database');

        return $application;
    }

    /**
     * The refusals of a retry; the domain asked for, if any.
     *
     * A copy that is still running has a live destination the retry would
     * destroy; it is refused before any Engine call so no second watcher
     * starts. A stale marker is ignored (Application::isStagingCreating).
     * Re-running the copy deletes the destination; only a failed install (or
     * a destination the Engine already dropped) may be retried.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function assertRetryable(Application $parent, Application $staging, array $params): ?string
    {
        if ($staging->isStagingCreating()) {
            throw ValidationException::withMessages([StagingService::CANNOT_RETRY]);
        }
        if (! $this->stagingIsRetryable($staging)) {
            throw ValidationException::withMessages([StagingService::CANNOT_RETRY]);
        }

        $requested = $this->nonEmptyString($params['domain'] ?? null);
        if ($requested !== null) {
            $this->domainRule->assertAllowed($parent, $requested);
        }

        return $requested;
    }

    /**
     * A destination already gone (404) is no failure of its teardown.
     *
     * @throws EngineRequestException
     */
    private static function rethrowUnlessGone(EngineRequestException $e): void
    {
        if ($e->engineStatus !== 404) {
            throw $e;
        }
    }

    /**
     * The Engine's staging copy of the same account name and domain. A
     * panelalpha.online name cannot be handed to the Engine: it is stored
     * without a proxy registration. It is left out and the Engine allocates
     * (and registers) a new one, as the first create does.
     *
     * @return array{new_username?: string, domain?: string, copy_databases: bool}
     */
    private static function engineParams(Application $staging, ?string $requested): array
    {
        /** @var array{new_username?: string, domain?: string, copy_databases: bool} $engineParams */
        $engineParams = [
            'new_username' => $staging->engine_username,
            'copy_databases' => true,
        ];
        $domain = $requested ?? $staging->domain;
        if ($domain !== null && $domain !== '' && ! StagingService::inOnlineZone($domain)) {
            $engineParams['domain'] = $domain;
        }

        return $engineParams;
    }

    /**
     * A retry starts a new copy: it is marked creating until the watcher
     * records the outcome. The row may be a failed staging the synchronizer
     * kept; a retry that reached the Engine clears the marker and re-links it.
     */
    private static function markCreating(Application $parent, Application $staging, Application $application): void
    {
        $application->forceFill([
            'staging_creating_at' => now(),
            'staging_create_failed_at' => null,
        ] + StagingService::linkFields($parent, StagingService::stagingName($parent, $staging->name, $application->name)))->save();
    }

    /**
     * A staging copy may only be retried when it failed, or when the Engine
     * already dropped the destination (a failed copy is deleted,
     * Engine `Jobs/CreateStaging.php:86-101`, `failed()`). Any other state is a working or
     * running staging and would be destroyed.
     */
    private function stagingIsRetryable(Application $staging): bool
    {
        // A creation the panel saw fail is retryable even when the Engine
        // already dropped the destination.
        if ($staging->staging_create_failed_at !== null) {
            return true;
        }

        // The Engine writes only `running` / `completed` / `failed`; `failed` here is the mirror's lagging copy of the
        // Engine's own failure, so it is retryable without a live poll.
        $payload = Payload::object($staging->engine_payload);
        $details = Payload::object($payload['details'] ?? null);
        $async = Payload::object($details['async_status'] ?? null);
        $status = Payload::nullableString($async['staging'] ?? null);
        if ($status === 'failed') {
            return true;
        }

        try {
            $project = (new ProjectsApi($staging->engine()))->show($staging->engineProject());
        } catch (EngineRequestException $e) {
            // 404: the Engine already cleaned up the failed copy.
            return $e->engineStatus === 404;
        }

        // The mirror payload can lag the Engine; the live status decides whether
        // the copy failed (failed installs may be retried).
        $details = Payload::object($project['details'] ?? null);
        $async = Payload::object($details['async_status'] ?? null);
        $live = Payload::nullableString($async['staging'] ?? null);

        return $live === 'failed';
    }

    private function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
