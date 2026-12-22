<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\CrossServerBackups;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\KeptBackup;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\BackupEncryption;
use Throwable;

/**
 * The backups of deleted projects. Only an administrator restores or deletes
 * one, in the Admin Area.
 *
 * An Engine keeps a deleted project's backups (`keep_backups` on the delete)
 * without any notion of the panel's users, until its retention or a delete
 * removes them. So the panel records each kept backup's owner and service
 * ({@see KeptBackup}). An Engine that cannot restore kept backups, and a
 * Community panel (no Admin Area, so nobody could restore them), delete them
 * with the project.
 *
 * A record goes when the Engine's kept list no longer holds its backup, checked
 * when the administrator's list is read ({@see self::synced()}) and daily
 * ({@see self::syncAll()}). An Engine that cannot be read keeps the records.
 *
 * A restore the Engine refuses as unreadable ({@see self::UNREADABLE_CODES})
 * marks the record instead of dropping it ({@see self::refuseRestore()}): the
 * backup is still there and the owner would be lost for good. Only the
 * {@see self::VERSION_BOUND_CODES} are retried once the Engine runs another
 * version.
 */
final class KeptBackups
{
    /**
     * The 409 codes of an Engine that cannot read a kept backup's record of its
     * deleted project, or that finds the backup holds too little to make the
     * project again, so it can never restore it as it runs now.
     *
     * Engine: core/app/Lib/Backup/DeletedProject.php:34 (`backup_without_project_record`: none, or a later format),
     * core/app/Lib/Project/Restore/KeptBackupSource.php:156 (`backup_project_record_unreadable`: a changed APP_KEY),
     * core/app/Lib/Project/Restore/KeptBackupSource.php:135 (`backup_without_account_config`: a container project's
     * backup taken before backups held its account's `~/.panelalpha`).
     */
    public const array UNREADABLE_CODES = ['backup_project_record_unreadable', 'backup_without_project_record', 'backup_without_account_config'];

    /**
     * The {@see self::UNREADABLE_CODES} another Engine version may read: no
     * record of the deleted project, or one in a format this Engine does not
     * read. A changed APP_KEY or a missing account configuration is permanent.
     *
     * Engine: core/app/Lib/Backup/DeletedProject.php:34 (`DeletedProject::of`),
     * core/app/Lib/Project/Restore/KeptBackupSource.php:156 (`KeptBackupSource::passwordHashes`),
     * core/app/Lib/Project/Restore/KeptBackupSource.php:126-139 (`KeptBackupSource::assertAccountConfigKept`).
     */
    public const array VERSION_BOUND_CODES = ['backup_without_project_record'];

    /** The Engine cannot be read now ({@see self::status()}). */
    public const string SERVER_UNREACHABLE = 'server_unreachable';

    /**
     * The backup's server was removed from the panel: nothing can reach the
     * backup any more, so it is never restorable and its record can only go.
     */
    public const string SERVER_REMOVED = 'server_removed';

    /** The Engine does not make a project from a kept backup (before 2.5.0). */
    public const string SERVER_UNSUPPORTED = 'server_unsupported';

    /** The Engine is deleting the backup (`async_status.delete`). */
    public const string DELETING = 'deleting';

    /** A backup of the files alone, or of the databases alone, makes no project. */
    public const string INCOMPLETE = 'incomplete';

    /**
     * The backup's manifest is sealed with a backup key the Engine does not
     * hold (`encryption.readable` false, {@see BackupEncryption}), so it
     * cannot read the backup's secret values until it is given that key.
     *
     * Engine: core/app/Lib/Backup/ManifestKey/RecordedEncryption.php:29 (`of`: cipher, key_fingerprint, readable),
     * core/app/Http/Resources/BackupResource.php:27.
     */
    public const string KEY_MISMATCH = 'backup_key_mismatch';

    public function __construct(
        private readonly ServiceDirectory $services,
        private readonly EngineResolver $engines,
        private readonly CommunityPanel $community,
        private readonly CrossServerBackups $cross,
    ) {}

    /**
     * The service whose owner the project's backups are kept for when it is
     * deleted, or null when they go with it: a live project (not a staging or
     * a template's copy) whose plan keeps backups after deletion
     * ({@see HostingService::$keepBackupsOnDelete}), on an Engine that can
     * restore them ({@see ProjectsApi::keepsBackupsOnDelete()}), on a panel
     * with an Admin Area.
     *
     * `$service` is the project's service when the directory no longer finds
     * it (an archived one); its plan decides as a live service's does.
     */
    public function keeperOf(Application $application, ?HostingService $service = null): ?HostingService
    {
        if ($application->staging_of_id !== null || $application->getAttribute('is_template') === true) {
            return null;
        }

        $service ??= $this->services->ofApplication($application);
        if (! $service->keepBackupsOnDelete) {
            return null;
        }

        return (new ProjectsApi($application->engine()))->keepsBackupsOnDelete() && ! $this->community->active() ? $service : null;
    }

    /**
     * Record the backups the Engine kept for a deleted project
     * (`kept_backup_ids` of its delete answer), with the Engine's kept list of
     * that name for their details. A list that cannot be read leaves only the
     * ids, filled in at the next sync.
     *
     * @param  list<int>  $ids
     */
    public function record(Application $application, HostingService $service, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $details = [];
        try {
            foreach ((new BackupsApi($application->engine()))->kept((string) $application->engine_username) as $backup) {
                $details[Payload::int($backup['id'] ?? null) ?? 0] = $backup;
            }
        } catch (EngineException|EngineValidationException) {
            // The ids are enough to find them again.
        }

        foreach ($ids as $id) {
            KeptBackup::query()->updateOrCreate(
                ['engine_id' => $application->engine_id, 'engine_backup_id' => $id],
                [
                    'project_username' => (string) $application->engine_username,
                    'domain' => $application->domain,
                    'user_id' => $service->userId,
                    'service_id' => $service->id,
                    'project_deleted_at' => Carbon::now(),
                ] + self::fromEngine($details[$id] ?? []),
            );
        }
    }

    /**
     * Bring the records in line with their Engines' kept lists, one read per
     * Engine that holds records, and answer what each Engine said: whether it
     * makes a project from a kept backup, or null when it could not be read
     * (its records stay as they were).
     *
     * @return array<int, bool|null> by Engine id
     */
    public function synced(): array
    {
        $engines = [];
        foreach (Payload::ints(KeptBackup::query()->distinct()->pluck('engine_id')->all()) as $engineId) {
            $engines[$engineId] = $this->syncEngine($engineId);
        }

        return $engines;
    }

    /**
     * Why the kept backup cannot be restored now, as a code, or null when it
     * can: its server removed from the panel ({@see self::serverRemoved()}),
     * a delete under way, its Engine (`$restores`: whether it makes a
     * project from a kept backup, null when it could not be read), a backup
     * that is not whole, a backup key the Engine lacks, or the Engine's own
     * refusal recorded on it ({@see self::refuseRestore()}).
     */
    public static function status(KeptBackup $kept, ?bool $restores, bool $serverRemoved = false): ?string
    {
        $backup = $kept->engine_data ?? [];
        $deleting = Payload::nullableString(Payload::object($backup['async_status'] ?? null)['delete'] ?? null);
        $contents = Payload::object($backup['contents'] ?? null);
        $encryption = BackupEncryption::ofRow($backup);

        return match (true) {
            $serverRemoved => self::SERVER_REMOVED,
            $deleting !== null && $deleting !== '' && $deleting !== 'failed' => self::DELETING,
            $restores === null => self::SERVER_UNREACHABLE,
            ! $restores => self::SERVER_UNSUPPORTED,
            $kept->restore_refused_code !== null => $kept->restore_refused_code,
            ($contents['files'] ?? true) !== true || ($contents['databases'] ?? true) !== true => self::INCOMPLETE,
            $encryption !== null && $encryption->isSealed() && $encryption->readable === false => self::KEY_MISMATCH,
            default => null,
        };
    }

    /**
     * Delete the kept backup on its Engine ({@see BackupsApi::deleteKept()}):
     * the record takes the Engine's answer (the delete under way) and goes
     * when the Engine's kept list no longer holds the backup. A backup the
     * Engine no longer keeps (404), or whose server was removed from the
     * panel, drops its record at once.
     *
     * @throws EngineException the Engine refused it (a read-only store: 409 `backup_container_read_only`), or a restore on another server reads it
     */
    public function delete(KeptBackup $kept): void
    {
        if ($this->serverRemoved($kept)) {
            $kept->delete();

            return;
        }
        $containerId = Payload::int(($kept->engine_data ?? [])['container_id'] ?? null);
        if ($containerId !== null && $this->cross->restoring($kept->engine_id, $containerId, $kept->project_username, $kept->engine_backup_id)) {
            throw new EngineRequestException(409, BackupService::RESTORED_INTO_PROJECT);
        }

        try {
            $answer = (new BackupsApi($this->engines->forEngine($kept->engine_id)))->deleteKept($kept->engine_backup_id);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 404) {
                $kept->delete();

                return;
            }

            throw $e;
        }

        if ($answer['backup'] !== []) {
            $kept->fill(self::fromEngine($answer['backup']))->save();
        }
    }

    /** Whether the kept backup's server is no longer one of the panel's. */
    public function serverRemoved(KeptBackup $kept): bool
    {
        return ! in_array($kept->engine_id, $this->engines->engineIds(), true);
    }

    /** Bring every record in line with its Engine's kept list (daily). */
    public function syncAll(): void
    {
        foreach (Payload::ints(KeptBackup::query()->distinct()->pluck('engine_id')->all()) as $engineId) {
            $this->syncEngine($engineId);
        }
    }

    /**
     * Read the Engine's kept list once: a record whose backup it no longer
     * holds goes, the others take its answer, and one the Engine refused to
     * restore for a reason another version may not have
     * ({@see self::VERSION_BOUND_CODES}) is restorable again once the Engine runs
     * another version. Answers whether that Engine makes a project from a kept
     * backup; an Engine that keeps no backups changes nothing (false), and one
     * that cannot be read changes nothing either (null).
     */
    public function syncEngine(int $engineId): ?bool
    {
        try {
            $engine = $this->engines->forEngine($engineId);
            $backups = new BackupsApi($engine);
            if (! $backups->keepsBackupsOnDelete()) {
                return false;
            }
            $listed = [];
            foreach ($backups->kept() as $backup) {
                $listed[Payload::int($backup['id'] ?? null) ?? 0] = $backup;
            }
            $restores = $backups->restoresKept();
        } catch (EngineException|EngineValidationException) {
            return null;
        }
        $version = EngineFeatures::version($engine);

        foreach (KeptBackup::query()->where('engine_id', $engineId)->get() as $kept) {
            $backup = $listed[$kept->engine_backup_id] ?? null;
            if ($backup === null) {
                $kept->delete();

                continue;
            }
            $kept->fill(self::fromEngine($backup));
            if (in_array($kept->restore_refused_code, self::VERSION_BOUND_CODES, true)
                && $version !== null && $version !== $kept->restore_refused_engine_version) {
                // Another Engine version may read it: restorable again.
                $kept->fill(['restore_refused_code' => null, 'restore_refused_engine_version' => null]);
            }
            $kept->save();
        }

        return $restores;
    }

    /**
     * The code of an Engine refusal of a kept backup's restore that says it can
     * no longer restore the backup ({@see self::UNREADABLE_CODES}), or null.
     *
     * @param  list<array<string, mixed>>  $problems  the Engine's `problems[]`
     */
    public static function unreadableCode(int $status, ?string $code, array $problems): ?string
    {
        if ($status !== 409) {
            return null;
        }
        $codes = [$code];
        foreach ($problems as $problem) {
            $codes[] = Payload::nullableString($problem['code'] ?? null);
        }
        foreach ($codes as $named) {
            if ($named !== null && in_array($named, self::UNREADABLE_CODES, true)) {
                return $named;
            }
        }

        return null;
    }

    /**
     * Mark a kept backup its Engine can no longer restore (nothing was
     * created): listed as not restorable, for good or while that Engine runs
     * this version ({@see self::VERSION_BOUND_CODES}). The record keeps the
     * Engine's code and version; the Engine's own reason goes to the log.
     */
    public function refuseRestore(KeptBackup $kept, string $code, string $reason): void
    {
        $version = null;
        try {
            $version = EngineFeatures::version($this->engines->forEngine($kept->engine_id));
        } catch (EngineException) {
            // The mark holds until an Engine version is known and differs.
        }

        $kept->fill(['restore_refused_code' => $code, 'restore_refused_engine_version' => $version])->save();

        Log::warning('The Engine can no longer restore a kept backup of a deleted project.', [
            'engine_id' => $kept->engine_id,
            'engine_backup_id' => $kept->engine_backup_id,
            'project_username' => $kept->project_username,
            'engine_version' => $version,
            'code' => $code,
            'reason' => $reason,
        ]);
    }

    /**
     * Why a kept backup cannot be restored, by its {@see self::status()} code,
     * in the administrator's words.
     */
    public static function refusalMessage(string $code): string
    {
        $key = 'client-area::general.kept_backup.'.$code;
        $message = __($key);

        return Payload::string($message === $key ? __('client-area::general.kept_backup.unrestorable') : $message);
    }

    /**
     * The columns of a kept backup as the Engine answers it (`KeptBackupResource`:
     * the backup resource plus `project_username`, `project_deleted_at`,
     * `project_kind`, `expires_at`).
     *
     * Engine: core/app/Http/Resources/KeptBackupResource.php:16-22,
     * core/app/Http/Resources/BackupResource.php:15-27.
     *
     * @param  array<string, mixed>  $backup
     * @return array<string, mixed>
     */
    private static function fromEngine(array $backup): array
    {
        if ($backup === []) {
            return [];
        }

        $columns = [
            'project_kind' => Payload::nullableString($backup['project_kind'] ?? null),
            'kind' => Payload::nullableString($backup['kind'] ?? null),
            'note' => Payload::nullableString($backup['note'] ?? null),
            'size_bytes' => Payload::int($backup['size_bytes'] ?? null),
            'backup_created_at' => self::time($backup['created_at'] ?? null),
            'expires_at' => self::time($backup['expires_at'] ?? null),
            'engine_data' => $backup,
        ];
        $deletedAt = self::time($backup['project_deleted_at'] ?? null);
        if ($deletedAt !== null) {
            $columns['project_deleted_at'] = $deletedAt;
        }

        return $columns;
    }

    private static function time(mixed $value): ?Carbon
    {
        $value = Payload::nullableString($value);
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
