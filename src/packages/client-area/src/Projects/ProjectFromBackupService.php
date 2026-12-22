<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\CrossServerBackups;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Jobs\Application\WatchRestoreIntoJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\KeptBackup;
use PanelAlpha\ClientArea\Provisioning\BackupSource;
use PanelAlpha\ClientArea\Provisioning\ProvisionRequest;
use PanelAlpha\ClientArea\Provisioning\ProvisionResult;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\ProjectName;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\StoredBackupRefusal;

/**
 * "Create from backup" in the new-site wizard: a new project of one of the
 * owner's services made from a full backup of one of their live projects; and
 * the administrator's restore of a deleted project's backup into a service
 * they choose ({@see self::restoreKept()}).
 *
 * The Engine restores a backup into a new project on the Engine that holds it
 * (`POST /projects/{u}/backups/{id}/restore-into`):
 *
 * - every Engine takes a container project's backup whose only database is
 *   the application's; one that `BackupsApi::restoresClassic()` takes PHP
 *   hosting sites and more databases too;
 * - a deleted project's kept backups ({@see KeptBackups}) are never offered to
 *   the Client Area; only an administrator restores one
 *   (`POST /backups/kept/{id}/restore-into`);
 * - a restore that fails after the 202 leaves the new project failed with the
 *   Engine's reason ({@see WatchRestoreIntoJob});
 * - a backup on another server than the chosen service is restored there
 *   when that server reads it from the store ({@see CrossServerRestore}); the
 *   list names those servers (`other_server_ids`).
 */
final class ProjectFromBackupService
{
    public const string NOT_ALLOWED = 'Creating a project from a backup is not available for this plan.';

    public const string INVALID_BACKUP = 'The selected backup cannot be used to create a project.';

    public const string BACKUP_GONE = 'The selected backup no longer exists: it may have been deleted. Choose another backup.';

    public const string CONTAINER_ONLY = 'Only backups of container projects can be used to create a project for now. Backups of WordPress and PHP sites cannot be used yet.';

    public const string FULL_BACKUP_ONLY = 'Only a completed backup of both the files and the databases can be used to create a project.';

    public const string OTHER_DATABASES = 'This backup holds databases besides the application\'s own, so it can only be restored into the project it was taken from.';

    public const string OTHER_SERVER = 'This backup is on another server than the chosen service. Choose a service on the same server as the backup\'s project.';

    public const string ENGINE_UNSUPPORTED = 'The server cannot create a project from a backup yet: its Engine needs an update.';

    public const string DISK_LIMIT = 'This backup is larger than the disk space the plan gives a project.';

    public const string DATABASE_UNSUPPORTED = 'This backup holds a database whose user cannot be carried into a new project.';

    /** The server took the restore and its answer was lost: a second try would find the domain taken, or make a second project. */
    public const string STILL_RESTORING = 'The server did not answer in time, but it may still create the project. Check your projects in a few minutes before you try again.';

    public const string NO_SERVICE = 'The selected service is not one of this user\'s services.';

    public const string SERVICE_NOT_ACTIVE = 'The selected service is not active.';

    /** How often a taken project name is tried again with another suffix. */
    private const int NAME_ATTEMPTS = 3;

    /** @var array<string, list<int>> the servers that read a store, by `<engine id>:<container id>` */
    private array $otherServers = [];

    public function __construct(
        private readonly ServiceDirectory $services,
        private readonly ApplicationRepository $applications,
        private readonly AccessResolver $access,
        private readonly BackupService $backups,
        private readonly ApplicationProvisioner $provisioner,
        private readonly OnboardingDomainStep $domainStep,
        private readonly ServiceOnboarding $onboarding,
        private readonly KeptBackups $kept,
        private readonly CrossServerBackups $cross,
        private readonly OnboardingGate $gate,
    ) {}

    /**
     * The backups the user can create a project from, newest first, in the
     * old `RestorableBackupResource` shape: those of their live projects
     * (`instance_deleted` false). A deleted project's kept backups are the
     * administrator's ({@see self::restoreKept()}), never listed here. Empty
     * when none of the user's services allows it, so no Engine is asked.
     *
     * @return list<array<string, mixed>>
     */
    public function restorable(Authenticatable $user): array
    {
        if ($this->allowingServices($user) === []) {
            return [];
        }

        $rows = [];
        foreach ($this->backupsOf($this->sources($user)) as [$application, $backup]) {
            if ($this->refusalOf($application, $backup) === null) {
                $rows[] = $this->row($application, $backup);
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$b['created_at'], $b['id']] <=> [$a['created_at'], $a['id']]);

        return $rows;
    }

    /**
     * Each project with each of its backups. A server that does not answer
     * hides only its backups.
     *
     * @param  list<Application>  $applications
     * @return list<array{Application, array<string, mixed>}>
     */
    private function backupsOf(array $applications): array
    {
        $byEngine = [];
        foreach ($applications as $application) {
            $byEngine[(int) $application->engine_id][$application->id] = $application;
        }

        $backups = [];
        foreach ($byEngine as $projects) {
            $lists = (new BackupsApi(reset($projects)->engine()))->listMany(array_map(static fn (Application $project): EngineProject => $project->engineProject(), $projects));
            foreach ($lists as $id => $list) {
                foreach (is_array($list) ? $list : [] as $backup) {
                    $backups[] = [$projects[$id], $backup];
                }
            }
        }

        return $backups;
    }

    /**
     * Create the project: the checks of the service, the backup, the plan's
     * project types and the domain, then the edition's provisioner (on the
     * backup's Engine), and
     * {@see WatchRestoreIntoJob} follows the restore. The backup is one of a
     * live project of the user's (`instance_id`); a deleted project's kept
     * backup is refused as an unknown one.
     *
     * @param  array{service_id: int, instance_id?: int|null, backup_id: int, domain?: string|null, name?: string|null}  $params
     *
     * @throws ValidationException
     */
    public function create(Authenticatable $user, array $params): ProvisionResult
    {
        // A demo panel makes no project ({@see DemoMode}): refused before any row is made.
        DemoMode::refuse();

        $service = $this->services->findForUser($user, $params['service_id']);
        if ($service === null || ! $service->owned || $service->status !== 'active' || ! $service->createFromBackupAllowed) {
            throw ValidationException::withMessages(['service_id' => [self::NOT_ALLOWED]]);
        }

        $instanceId = $params['instance_id'] ?? null;
        if ($instanceId === null || $instanceId < 1) {
            throw ValidationException::withMessages(['backup_id' => [self::INVALID_BACKUP]]);
        }
        $source = $this->liveSource($user, $instanceId, $params['backup_id']);
        $this->assertPlanTakesProjectOf($service, $source);

        return $this->start($user, $service, $source, Payload::nullableString($params['domain'] ?? null), Payload::nullableString($params['name'] ?? null));
    }

    /**
     * The new project is of the backup's project's type, which the chosen
     * service's plan must allow as for any other new project.
     *
     * @throws ValidationException
     */
    private function assertPlanTakesProjectOf(HostingService $service, BackupSource $source): void
    {
        if ($source->project !== null) {
            $this->gate->assertProjectTypeOf($service, $source->project);
        }
    }

    /**
     * The administrator's restore of a deleted project's kept backup
     * ({@see KeptBackups}) into an active service of `$owner`. The plan's
     * "create from backup" switch does not apply (the administrator decides);
     * otherwise it goes as a client's create would, with the owner's domain
     * checks and the service's limits.
     *
     * @throws ValidationException
     */
    public function restoreKept(Authenticatable $owner, int $serviceId, KeptBackup $kept, ?string $domain, ?string $name): ProvisionResult
    {
        // A demo panel makes no project ({@see DemoMode}): refused before any row is made.
        DemoMode::refuse();

        $service = $this->services->findForUser($owner, $serviceId);
        if ($service === null || ! $service->owned) {
            throw ValidationException::withMessages(['service_id' => [self::NO_SERVICE]]);
        }
        if ($service->status !== 'active') {
            throw ValidationException::withMessages(['service_id' => [self::SERVICE_NOT_ACTIVE]]);
        }

        $restores = $this->kept->syncEngine($kept->engine_id);
        $kept = $kept->fresh();
        if ($kept === null) {
            throw ValidationException::withMessages(['backup_id' => [self::INVALID_BACKUP]]);
        }
        $refusal = KeptBackups::status($kept, $restores, $this->kept->serverRemoved($kept));
        if ($refusal !== null) {
            throw ValidationException::withMessages(['backup_id' => [KeptBackups::refusalMessage($refusal)]]);
        }

        return $this->start($owner, $service, BackupSource::kept($kept), $domain, $name);
    }

    /**
     * The domain, the new project's name, the provisioner and the watch of the
     * restore, for a live or a kept backup alike.
     *
     * @throws ValidationException
     */
    private function start(Authenticatable $user, HostingService $service, BackupSource $source, ?string $domain, ?string $name): ProvisionResult
    {
        $domain = $this->domain($user, $service, $domain, $name);
        $name = ProjectName::suggest(self::nameHint($domain, $name, $source->projectUsername())) ?? 'restored';

        $result = $this->provision($user, $service, $source, $domain, $name);
        // A restore onto another server is followed with its task (the failure's
        // code) and the backup in the store (what to set again afterwards). A
        // deleted site's backup: the site moves, so its cron jobs and
        // additional domains are set up again too.
        $stored = $result->restoredFrom?->stored;
        WatchRestoreIntoJob::dispatch(
            $result->application->id,
            now()->getTimestamp(),
            0,
            $stored !== null ? $result->taskId : null,
            $stored === null ? null : $stored->reference() + ['moved' => $source->keptBackup !== null],
        );

        return $result;
    }

    /**
     * @return list<HostingService> the user's owned, active services that allow it
     */
    private function allowingServices(Authenticatable $user): array
    {
        return array_values(array_filter(
            $this->services->forUser($user),
            static fn (HostingService $service): bool => $service->owned && $service->status === 'active' && $service->createFromBackupAllowed,
        ));
    }

    /**
     * The user's live projects in services they own: container projects, and PHP hosting
     * ones on an Engine that restores them; stagings and other people's
     * projects shared with the user are not sources.
     *
     * @return list<Application>
     */
    private function sources(Authenticatable $user): array
    {
        $visible = $this->applications->forUser($user, false)->all();
        $sources = [];
        foreach ($this->services->forUser($user) as $service) {
            if (! $service->owned) {
                continue;
            }
            foreach ($this->services->applicationsOf($service, array_values($visible)) as $application) {
                if ($application->staging_of_id === null
                    && $application->status === 'active'
                    && ($application->isContainer() || self::restoresClassic($application))
                    && $this->access->allows($user, $application, 'wordpress.manage_backups')) {
                    $sources[$application->id] = $application;
                }
            }
        }

        return array_values($sources);
    }

    /**
     * A live project's backup: the project is one the user can see and owns,
     * and the backup one the Engine would restore. A PHP hosting project on an
     * Engine that restores only container backups is refused with the reason,
     * not as an unknown backup.
     *
     * @throws ValidationException
     */
    private function liveSource(Authenticatable $user, int $id, int $backupId): BackupSource
    {
        try {
            $application = $this->applications->findForUser($user, $id);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages(['backup_id' => [self::INVALID_BACKUP]]);
        }

        if (! $application->isContainer() && ! self::restoresClassic($application)) {
            throw ValidationException::withMessages(['backup_id' => [self::CONTAINER_ONLY]]);
        }

        foreach ($this->sources($user) as $source) {
            if ($source->is($application)) {
                $this->assertUsable($application, $backupId);

                return new BackupSource($application, $backupId);
            }
        }

        throw ValidationException::withMessages(['backup_id' => [self::INVALID_BACKUP]]);
    }

    /**
     * @throws ValidationException
     */
    private function assertUsable(Application $source, int $backupId): void
    {
        try {
            $backup = (new BackupsApi($source->engine()))->show($source->engineProject(), $backupId);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 404) {
                // The project is the user's own, so a backup it lacks was deleted since the list.
                throw ValidationException::withMessages(['backup_id' => [self::BACKUP_GONE]]);
            }

            throw ValidationException::withMessages(['backup_id' => [EngineErrors::message($e)]]);
        } catch (EngineException $e) {
            throw ValidationException::withMessages(['backup_id' => [EngineErrors::message($e)]]);
        }

        $refusal = $this->refusalOf($source, $backup);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['backup_id' => [$refusal]]);
        }
    }

    /**
     * Why the Engine would not restore this backup into a new project, or
     * null when it would: a completed backup of the files and the databases,
     * being deleted by no one, whose only database is the project's application database
     * unless the Engine restores the others (`ProjectRestore::assertRestorable()`).
     *
     * @param  array<string, mixed>  $backup  the Engine `BackupResource`
     */
    private function refusalOf(Application $source, array $backup): ?string
    {
        $status = Payload::object($backup['async_status'] ?? null);
        $contents = Payload::object($backup['contents'] ?? null);
        $presented = $this->backups->present($backup);
        $parts = Payload::object($presented['parts'] ?? null);

        $deleting = Payload::nullableString($status['delete'] ?? null);
        if (Payload::nullableString($status['backup'] ?? null) !== 'completed'
            || ($deleting !== null && $deleting !== '' && $deleting !== 'failed')
            || ($contents['files'] ?? true) !== true
            || ($contents['databases'] ?? true) !== true
            || ($parts['files'] ?? false) !== true) {
            return self::FULL_BACKUP_ONLY;
        }

        // An Engine that restores the others carries every database.
        if (self::restoresClassic($source)) {
            return null;
        }

        $prefix = $source->mysqlPrefix();
        $appDatabase = ($prefix !== '' ? $prefix : $source->engine_username.'_').'app';
        foreach (Payload::strings($parts['databases'] ?? []) as $database) {
            if ($database !== $appDatabase) {
                return self::OTHER_DATABASES;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $backup  the Engine `BackupResource`
     * @return array<string, mixed>
     */
    private function row(Application $source, array $backup): array
    {
        $presented = $this->backups->present($backup);

        return [
            'id' => $presented['id'],
            'instance_id' => $source->id,
            'domain' => $source->presentedDomain(),
            'name' => $source->engine_username,
            'instance_deleted' => false,
            'created_at' => Payload::string($backup['created_at'] ?? null),
            'size' => $presented['size'],
            'type' => $presented['type'],
            'note' => $presented['note'],
            'version' => null,
            'server_id' => $source->engine_id,
            'other_server_ids' => $this->otherServers($source->engine_id, Payload::int($backup['container_id'] ?? null)),
            'encryption' => $presented['encryption'],
        ];
    }

    /**
     * The other servers a backup can be restored on: those that read its
     * store ({@see CrossServerBackups::targetsOf()}); none for a backup on its
     * server's own disk. Asked once per store in a listing.
     *
     * @return list<int>
     */
    private function otherServers(int $engineId, ?int $containerId): array
    {
        if ($containerId === null) {
            return [];
        }

        return $this->otherServers[$engineId.':'.$containerId] ??= $this->cross->targetsOf($engineId, $containerId);
    }

    /** Whether the project's Engine restores a PHP hosting or multi-database backup into a new project. */
    private static function restoresClassic(Application $application): bool
    {
        return (new BackupsApi($application->engine()))->restoresClassic();
    }

    /**
     * The new project's domain: the one chosen, checked as the domain step
     * checks it (free, allowed by the plan), else the plan's generated one,
     * else none (the Engine allocates one).
     *
     * @throws ValidationException
     */
    private function domain(Authenticatable $user, HostingService $service, ?string $domain, ?string $name): ?string
    {
        $domain = strtolower(trim((string) $domain));
        if ($domain === '') {
            if ($this->onboarding->homeFields($service)['ask_for_domain']) {
                throw ValidationException::withMessages(['domain' => [OnboardingDomainStep::DOMAIN_REQUIRED]]);
            }
            $domain = (string) $this->onboarding->generatedDomain($service, $name);
            if ($domain === '') {
                return null;
            }
        }

        $this->domainStep->assertDomainAllowed($user, $service, $domain);

        return $domain;
    }

    /** The project name comes from the domain's first label, the site name or the source's name. */
    private static function nameHint(?string $domain, mixed $name, string $sourceName): string
    {
        if ($domain !== null && $domain !== '') {
            return explode('.', $domain)[0];
        }
        $name = is_string($name) ? trim($name) : '';

        return $name !== '' ? $name : $sourceName;
    }

    /**
     * The provisioner's run, with a taken project name tried again with a
     * numeric suffix (the Engine answers `name_taken`/`name_unavailable` on
     * `new_username`, or 409 `database_exists` when a database name the new
     * project would get is taken).
     *
     * @throws ValidationException
     */
    private function provision(Authenticatable $user, HostingService $service, BackupSource $source, ?string $domain, string $name): ProvisionResult
    {
        $candidate = $name;
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->provisioner->provision($user, new ProvisionRequest(
                    domain: $domain,
                    username: $candidate,
                    serviceId: $service->id,
                    restoreFrom: $source,
                ));
            } catch (EngineValidationException $e) {
                if ($attempt >= self::NAME_ATTEMPTS || ! self::isNameProblem($e)) {
                    throw self::refusal($e);
                }
            } catch (EngineRequestException $e) {
                // The other server's own refusal of the backup in the store
                // (a store it cannot read is a 502 with a code).
                $code = StoredBackupRefusal::code($e);
                if (StoredBackupFailure::knows($code) && $code !== StoredBackupRefusal::DATABASE_EXISTS) {
                    throw ValidationException::withMessages(['backup_id' => [StoredBackupFailure::message($code)]]);
                }
                if ($source->keptBackup !== null) {
                    $this->refuseKept($source->keptBackup, $e);
                }
                // An Engine before restore-into (2.4.0) has no such route.
                if (in_array($e->engineStatus, [404, 405], true)) {
                    throw ValidationException::withMessages(['backup_id' => [self::ENGINE_UNSUPPORTED]]);
                }
                if ($e->engineStatus !== 409 || $attempt >= self::NAME_ATTEMPTS || ! self::isNameProblem($e)) {
                    throw ValidationException::withMessages(['backup_id' => [EngineErrors::message($e)]]);
                }
            } catch (EngineUnavailableException $e) {
                throw ValidationException::withMessages(['backup_id' => [$e->answeredTooSlowly() ? self::STILL_RESTORING : EngineErrors::message($e)]]);
            } catch (EngineException $e) {
                throw ValidationException::withMessages(['backup_id' => [EngineErrors::message($e)]]);
            }
            $candidate = substr($name, 0, 11).random_int(1000, 9999);
        }
    }

    /**
     * The Engine's refusals of a kept backup's restore-into that are the
     * backup's: a 404 is a backup the Engine no longer keeps, and an unreadable
     * 409 marks the record. Neither created anything.
     *
     * Engine: core/app/Http/Controllers/KeptBackupController.php:201 (404 `Kept backup not found`),
     * core/app/Http/Controllers/KeptBackupController.php:187-189 (the record is read before the project is created).
     *
     * @throws ValidationException
     */
    private function refuseKept(KeptBackup $backup, EngineRequestException $e): void
    {
        if ($e->engineStatus === 404) {
            throw ValidationException::withMessages(['backup_id' => [self::INVALID_BACKUP]]);
        }
        $code = KeptBackups::unreadableCode($e->engineStatus, $e->engineCode, $e->problems);
        if ($code === null) {
            return;
        }
        $this->kept->refuseRestore($backup, $code, $e->engineMessage ?? $e->getMessage());

        throw ValidationException::withMessages(['backup_id' => [KeptBackups::refusalMessage($code)]]);
    }

    private static function isNameProblem(EngineRequestException|EngineValidationException $e): bool
    {
        // Engine: core/app/System/Project/Backup/RestoredDatabases.php:42 (`database_exists` on `new_username`)
        return $e->hasProblem('name_taken', 'name_unavailable', 'database_exists')
            || ($e instanceof EngineRequestException && ProjectsApi::isNameBeingDeleted($e));
    }

    /** The Engine's own refusals of the backup, in the panel's words. */
    private static function refusal(EngineValidationException $e): ValidationException
    {
        foreach ($e->problems as $problem) {
            $message = match ($problem['code'] ?? null) {
                'restore_into_unsupported' => self::CONTAINER_ONLY,
                'restore_into_other_databases' => self::OTHER_DATABASES,
                // Engine: core/app/Lib/Project/ProjectRestore.php:74-80 (on the disk limit the plan gives)
                'backup_exceeds_disk_limit' => self::DISK_LIMIT,
                // Engine: core/app/System/Project/Backup/RestoredDatabases.php:37
                'restore_into_database_unsupported' => self::DATABASE_UNSUPPORTED,
                // A backup read from a store on another server, refused by that server.
                default => StoredBackupFailure::knows(Payload::nullableString($problem['code'] ?? null))
                    ? StoredBackupFailure::message(Payload::nullableString($problem['code'] ?? null))
                    : null,
            };
            if ($message !== null) {
                return ValidationException::withMessages(['backup_id' => [$message]]);
            }
        }

        return EngineErrors::validation($e);
    }
}
