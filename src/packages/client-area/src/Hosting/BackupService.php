<?php

namespace PanelAlpha\ClientArea\Hosting;

use Cron\CronExpression;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Api\MysqlApi;
use PanelAlpha\EngineClient\Api\UsageApi;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Support\BackupEncryption;
use PanelAlpha\ClientArea\Contracts\BackupDestination;
use PanelAlpha\ClientArea\Contracts\BackupLimits;
use PanelAlpha\ClientArea\Contracts\DefaultBackupSchedule;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Projects\DeployState;
use PanelAlpha\ClientArea\Projects\ProjectBackupDetails;
use PanelAlpha\ClientArea\Projects\ProjectReplaceMark;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Throwable;

/**
 * Backups of one project. The Engine owns the backup rows and the objects;
 * the panel presents them in the old Client Area shape, resolves the one
 * backup container and follows every `202` task so the CA's
 * `async_status`/notifications end.
 */
final class BackupService
{
    public function __construct(
        private readonly BackupDestination $destination,
        private readonly ProjectBackupDetails $details,
        private readonly DefaultBackupSchedule $startingSchedule,
        private readonly BackupLimits $limits,
        private readonly DeployState $deployState,
    ) {}

    /**
     * No backup container is configured on the Engine, so a backup cannot be
     * stored. The Engine exposes no `enabled` flag, so the first container is used.
     */
    public const NO_CONTAINER_REFUSAL = 'Backups are not available until the Engine has a backup container.';

    /** Old `api/custom_validation.invalid_action` (key 0). */
    public const INVALID_ACTION = 'Invalid action';

    /** Old `api/custom_validation.cannot_delete_backup` text. */
    public const CANNOT_DELETE_BACKUP = 'Cannot delete a backup that is being created.';

    /** Old `api/custom_validation.invalid_frequency_settings` text. */
    public const INVALID_FREQUENCY = 'The automatic backup frequency settings are invalid.';

    /** Cron runs a day-of-month only in months that have it: the 29th to 31st skip the shorter months. */
    public const MONTH_DAY_OVER_28 = 'A monthly automatic backup runs on a day from 1 to 28, so that it runs every month. Choose a day from 1 to 28.';

    /** The last day a monthly automatic backup may run on. */
    private const int MAX_MONTH_DAY = 28;

    /** Old `api/custom_validation.backups_limit_reached` text. */
    public const LIMIT_REACHED = 'Backup cannot be created because the limit has been reached.';

    /**
     * The backups already take the plan's backup size (`backups_maximum_size`,
     * GB). A backup's size is only known once it is written, so the limit is
     * checked against what the backups already take.
     */
    public const SIZE_LIMIT_REACHED = 'Backup cannot be created because the backups already take %s GB of the plan\'s %s GB backup size limit. Delete a backup to make room.';

    /** Old `api/messages.backup_space_not_available` text. */
    public const SPACE_NOT_AVAILABLE = 'Not enough space available on the hosting account for backup.';

    /** Old Client Area `notification.instance.backup.restoreLatest.inProgress` text. */
    public const RESTORE_IN_PROGRESS = 'A backup restoration is already in progress.';

    /** Old Client Area `notification.instance.backup.restoreLatest.none` text. */
    public const NO_BACKUP_TO_RESTORE = 'There is no backup to restore.';

    /** A caller confirmed a backup that is no longer the newest one it can restore. */
    public const LATEST_BACKUP_CHANGED = 'A newer backup is available. Review the latest backup and try again.';

    /**
     * The panel still installs or imports WordPress on the project: a backup
     * would hold the placeholder page and no database, and a restore would
     * race the install.
     */
    public const INSTALLATION_IN_PROGRESS = DeployState::INSTALLATION_IN_PROGRESS;

    /** A restore asked for the databases of a backup that holds none. */
    public const NO_DATABASE_IN_BACKUP = 'This backup holds no database to restore.';

    /** A restore asked for the files of a backup that holds none. */
    public const NO_FILES_IN_BACKUP = 'This backup holds no files to restore.';

    /** Another manual backup of the project is being started (the starts of one project take turns). */
    public const START_BUSY = 'Another backup of this project is being started. Try again in a moment.';

    /**
     * The lock a project's manual backup start holds from the limit check
     * until the Engine has the backup's row (+ the project id), so parallel
     * starts count each other's backups.
     */
    public const START_LOCK = 'client-area:backup-start:';

    /** The backup statuses (`async_status.*`) of a backup that is still being written, removed or restored. */
    private const RUNNING = ['pending', 'in_progress'];

    /**
     * The project's backups, newest first, in the old `BackupResource` shape,
     * plus the `meta.usage` the CA's usage cards read.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{usage: array<string, mixed>}}
     */
    public function list(Application $application): array
    {
        $rows = $this->rows($application);

        $this->details->rememberBackups($application, $rows);

        return [
            'data' => $rows,
            'meta' => ['usage' => $this->usage($rows, $this->limits->limitsFor($application))],
        ];
    }

    /**
     * The project's backups from the Engine, newest first, each presented.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Application $application): array
    {
        $rows = [];
        foreach ((new BackupsApi($application->engine()))->list($application->engineProject()) as $backup) {
            $rows[] = $this->present($backup);
        }

        return $rows;
    }

    /**
     * The old panel's backup usage: the manual and automatic backups counted,
     * the size of every backup in GB with two decimals, each with the
     * project's limit (null: unlimited). A backup being deleted counts for
     * nothing, and a failed backup takes no place in the count (it holds no
     * backup); its size, if the Engine kept any, still counts.
     *
     * @param  list<array<string, mixed>>  $rows  presented backups
     * @param  array{manual_max: int|null, automatic_max: int|null, size_max: int|null, exclude_from_disk_quota: bool}  $limits
     * @return array{manual_backups_number: array{total: int, max: int|null}, automatic_backups_number: array{total: int, max: int|null}, backups_size: array{total: float, max: int|null}}
     */
    private function usage(array $rows, array $limits): array
    {
        $manual = 0;
        $automatic = 0;
        $size = 0;
        foreach ($rows as $row) {
            // A backup being deleted is already gone for the limits: the
            // Engine lists it until its delete task ends, and a manual backup
            // made right after deleting the last one must not be refused.
            if (in_array(Payload::object($row['async_status'] ?? null)['delete'] ?? null, self::RUNNING, true)) {
                continue;
            }
            $size += Payload::int($row['size'] ?? null) ?? 0;
            if ((Payload::object($row['async_status'] ?? null)['create'] ?? null) === 'failed') {
                continue;
            }
            if ($row['type'] === 'automatic') {
                $automatic++;
            } else {
                $manual++;
            }
        }

        return [
            'manual_backups_number' => ['total' => $manual, 'max' => $limits['manual_max']],
            'automatic_backups_number' => ['total' => $automatic, 'max' => $limits['automatic_max']],
            'backups_size' => ['total' => round((float) $size / 1073741824.0, 2), 'max' => $limits['size_max']],
        ];
    }

    /**
     * A manual backup the project's limits allow, as in the old panel: not
     * while the manual backups have reached their number or all backups their
     * size. Unless the plan keeps backups out of the disk quota, the project's
     * files and databases must also fit in what the quota leaves.
     *
     * @throws ValidationException
     */
    public function assertCanCreateManual(Application $application, bool $files, bool $databases): void
    {
        $limits = $this->limits->limitsFor($application);

        if ($limits['manual_max'] !== null || $limits['size_max'] !== null) {
            $usage = $this->usage($this->rows($application), $limits);
            $manual = $usage['manual_backups_number'];
            $size = $usage['backups_size'];
            if ($manual['max'] !== null && $manual['total'] >= $manual['max']) {
                throw ValidationException::withMessages([self::LIMIT_REACHED]);
            }
            if ($size['max'] !== null && $size['total'] >= $size['max']) {
                throw ValidationException::withMessages([sprintf(self::SIZE_LIMIT_REACHED, self::gb($size['total']), self::gb($size['max']))]);
            }
        }

        if (! $limits['exclude_from_disk_quota'] && ! $this->hasBackupSpace($application, $files, $databases)) {
            throw ValidationException::withMessages([self::SPACE_NOT_AVAILABLE]);
        }
    }

    /** A size in GB as the usage card shows it: two decimals at most, no trailing zeros. */
    private static function gb(float|int $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /**
     * Room for a new backup: without a disk quota there is room; otherwise the
     * project's files and databases must be smaller than the quota less the
     * project's usage. The Engine reports the storage in MB.
     */
    private function hasBackupSpace(Application $application, bool $files, bool $databases): bool
    {
        if (! $files && ! $databases) {
            return true;
        }

        $storage = Payload::object((new UsageApi($application->engine()))->usage($application->engineProject())['storage'] ?? null);
        $maximum = Payload::limit($storage['maximum'] ?? null);
        if ($maximum === null) {
            return true;
        }
        $usage = (Payload::int($storage['usage'] ?? null) ?? 0) * 1048576;
        $available = $maximum * 1048576 - $usage;

        $required = $files ? $usage : 0;
        if ($databases) {
            foreach ((new MysqlApi($application->engine()))->databases($application->engineProject()) as $database) {
                $required += Payload::int($database['size_bytes'] ?? null) ?? 0;
            }
        }

        return $required < $available;
    }

    /**
     * Start a manual backup. The CA's `backupDirectory`/`backupDatabase` become
     * the Engine's `files`/`databases`; both false is refused before the Engine.
     *
     * @param  array<string, mixed>  $params  validated BackupStoreRequest
     * @return array{success: true, data: array<string, mixed>}
     */
    public function create(Application $application, array $params): array
    {
        $files = (bool) ($params['backupDirectory'] ?? false);
        $databases = (bool) ($params['backupDatabase'] ?? false);
        if (! $files && ! $databases) {
            throw ValidationException::withMessages([
                'backupDirectory' => ['Choose files or databases to back up.'],
            ]);
        }

        $backup = $this->start($application, $files, $databases, Payload::nullableString($params['backupNote'] ?? null), $this->convertFrom($application, Payload::int($params['convert_from_id'] ?? null)));
        $this->watch($application, $backup, 'create');

        // The Engine's new row repeats the parts it was asked for, but a
        // project without a database gets a backup without one: the answer
        // does not promise a database the backup will not hold.
        $row = $this->present($backup);
        if ($databases && $row['database'] === true && $row['parts'] === null && ! $this->hasDatabase($application)) {
            $row['database'] = false;
        }

        return ['success' => true, 'data' => $row];
    }

    /**
     * The incremental backup a convert to a full backup is made of (1.x
     * `convert_from_id`). Only a control-panel server's backups can be
     * incremental, and only it takes `convert_from`; an Engine's backups are
     * all full, so there a convert makes a new full backup, as before.
     */
    private function convertFrom(Application $application, ?int $id): ?int
    {
        if ($id === null) {
            return null;
        }
        try {
            $backup = (new BackupsApi($application->engine()))->show($application->engineProject(), $id);
        } catch (EngineException) {
            return null;
        }

        return Payload::nullableString($backup['mode'] ?? null) === 'incremental' ? $id : null;
    }

    /** Whether the project has a database; true when the Engine cannot say, so the asked-for flag stays. */
    private function hasDatabase(Application $application): bool
    {
        try {
            return (new MysqlApi($application->engine()))->databases($application->engineProject()) !== [];
        } catch (EngineException) {
            return true;
        }
    }

    /**
     * Start a manual backup and answer the Engine's `202` row without the CA
     * rows, so a caller outside the backups table can wait for the Engine task
     * it names (the WordPress core update's backup box).
     *
     * @return array<string, mixed> the Engine `BackupResource`
     */
    public function start(Application $application, bool $files, bool $databases, ?string $note = null, ?int $convertFrom = null): array
    {
        if ($application->isUnmade()) {
            throw ValidationException::withMessages([self::INVALID_ACTION]);
        }
        $this->assertNotInstalling($application);

        // The limit counts the Engine's backups, and a backup is counted only
        // once the Engine has its row: the project's starts take turns, so
        // parallel starts never all pass the limit.
        try {
            return Cache::lock(self::START_LOCK.$application->id, 120)->block(30, function () use ($application, $files, $databases, $note, $convertFrom): array {
                $this->assertCanCreateManual($application, $files, $databases);

                $params = [
                    'container' => $this->container($application),
                    'files' => $files,
                    'databases' => $databases,
                    'note' => $note,
                ];
                if ($convertFrom !== null) {
                    $params['convert_from'] = $convertFrom;
                }

                return (new BackupsApi($application->engine()))->create($application->engineProject(), $params);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([self::START_BUSY]);
        }
    }

    /**
     * Restore a backup. The CA sends booleans; the Engine filters by name:
     * only the files is `only.files`, only the databases is `exclude.files`
     * (the database names are not known to the panel). Another project's
     * backup is not found, whatever the body, as for a download or a delete:
     * a refusal of the body would confirm it exists. A restore is refused
     * while another of the project is queued or running: the Engine would run
     * each after the other, replacing the project again. A database restore puts
     * back the `home` and `siteurl` of the day of the backup; the watcher
     * moves them back to where the site answers now.
     *
     * @param  array<string, mixed>  $params  validated RestoreBackupRequest
     * @param  array<string, mixed>|null  $backup  the backup, presented, when the caller has read it
     * @return array<string, mixed> the backup as the Engine answered the restore, presented, with its `task_id`
     *                              (the Engine task a caller such as the MCP `backup_restore` follows with `task_get`)
     */
    public function restore(Application $application, int $backupId, array $params, ?array $backup = null): array
    {
        $this->assertNotInstalling($application);
        $this->assertNoWordPressOperation($application);

        $api = new BackupsApi($application->engine());
        $backup ??= $this->present($api->show($application->engineProject(), $backupId));

        [$directory, $database] = self::restoredParts($params);
        self::assertRestoreConfirmed($params);
        $this->assertHolds($backup, $directory, $database);
        self::assertNoRestoreRunning($this->rows($application));

        $siteHost = $database ? self::siteHost($application) : null;
        $restored = self::startRestore($api, $application, $backupId, self::engineRestoreParams($params, $directory, $database));
        $this->watch($application, $restored, 'restore', siteHost: $siteHost, restoresFiles: $directory);

        return $this->present($restored) + ['task_id' => Payload::int(Payload::object($restored['async_status'] ?? null)['task_id'] ?? null)];
    }

    /**
     * The files and the databases flags of a restore; at least one is asked.
     *
     * @param  array<string, mixed>  $params
     * @return array{bool, bool}
     *
     * @throws ValidationException
     */
    private static function restoredParts(array $params): array
    {
        $directory = (bool) ($params['restoreDirectory'] ?? false);
        $database = (bool) ($params['restoreDatabase'] ?? false);
        if (! $directory && ! $database) {
            throw ValidationException::withMessages([
                'restoreDirectory' => ['Choose files or databases to restore.'],
            ]);
        }

        return [$directory, $database];
    }

    /**
     * The CA's restore modal is the confirmation, so the panel sends
     * `confirm:true` itself; a caller that sends `confirm:false` is refused
     * before any Engine call.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private static function assertRestoreConfirmed(array $params): void
    {
        if (array_key_exists('confirm', $params) && (bool) $params['confirm'] === false) {
            throw ValidationException::withMessages([
                'confirm' => ['Confirm the restore before restoring a backup.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{confirm: bool, only?: array<string, mixed>, exclude?: array<string, mixed>, delete_existing_files?: bool}
     */
    private static function engineRestoreParams(array $params, bool $directory, bool $database): array
    {
        $engineParams = ['confirm' => true];
        if ($directory && ! $database) {
            $engineParams['only'] = ['files' => true];
        } elseif ($database && ! $directory) {
            $engineParams['exclude'] = ['files' => true];
        }
        if ($directory) {
            $engineParams['delete_existing_files'] = (bool) ($params['deleteExistingFiles'] ?? true);
        }

        return $engineParams;
    }

    /**
     * Starts the Engine restore. The file manager and the WordPress tools
     * refuse writes while the restore replaces the project
     * ({@see ProjectReplaceMark}); the mark is set before the Engine call so a
     * fast watcher cannot clear it first. A refused restore leaves a mark
     * another restore or push set.
     *
     * @param  array{confirm: bool, only?: array<string, mixed>, exclude?: array<string, mixed>, delete_existing_files?: bool}  $engineParams
     * @return array<string, mixed> the backup as the Engine answered
     */
    private static function startRestore(BackupsApi $api, Application $application, int $backupId, array $engineParams): array
    {
        $owned = ProjectReplaceMark::start($application->id);

        try {
            return $api->restore($application->engineProject(), $backupId, $engineParams);
        } catch (Throwable $e) {
            if ($owned) {
                ProjectReplaceMark::end($application->id);
            }

            throw $e;
        }
    }

    /**
     * The host of the WordPress `home` option, lower-cased: where the site
     * answers. Null for a project that is not WordPress, or when it cannot be
     * read (the restore then changes no address).
     */
    public static function siteHost(Application $application): ?string
    {
        if ($application->type !== Application::TYPE_WORDPRESS) {
            return null;
        }

        try {
            $home = (new WordPressApi($application->engine(), $application->wordpressInstallPath()))
                ->option($application->engineProject(), 'home');
        } catch (Throwable) {
            return null;
        }

        $url = Payload::nullableString(Payload::object($home)['value'] ?? null);
        $host = $url === null ? null : parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /**
     * @throws ValidationException while the panel installs WordPress on the project
     */
    private function assertNotInstalling(Application $application): void
    {
        if ($this->deployState->panelInstallRunning($application)) {
            throw ValidationException::withMessages([self::INSTALLATION_IN_PROGRESS]);
        }
    }

    /**
     * A plugin, theme or core install or update the panel queued runs WP-CLI on the files and the database the
     * restore replaces, and the Engine does not know about it. The restore answers the busy 409 the Engine gives a
     * restore during a backup. A row older than the job's own time limit is a dead worker's and blocks nothing.
     *
     * @throws EngineRequestException 409 while such an operation is queued or running
     */
    private function assertNoWordPressOperation(Application $application): void
    {
        $running = WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->whereIn('status', [WordPressAsyncStatus::PENDING, WordPressAsyncStatus::IN_PROGRESS])
            ->where('updated_at', '>=', now()->subSeconds(RunWordPressActionJob::TIMEOUT_SECONDS))
            ->exists();
        if ($running) {
            throw new EngineRequestException(409, EngineText::SAFE_REFUSAL);
        }
    }

    /**
     * A restore asks only for parts the backup holds: with no filter the Engine
     * restores whatever the backup has and reports success. A backup whose
     * parts are not known yet is left to the Engine.
     *
     * @param  array<string, mixed>  $backup  presented backup
     *
     * @throws ValidationException
     */
    private function assertHolds(array $backup, bool $directory, bool $database): void
    {
        $parts = $backup['parts'] ?? null;
        if (! is_array($parts)) {
            return;
        }

        if ($database && ($parts['databases'] ?? []) === []) {
            throw ValidationException::withMessages(['restoreDatabase' => [self::NO_DATABASE_IN_BACKUP]]);
        }
        if ($directory && ($parts['files'] ?? false) !== true && ($parts['volumes'] ?? []) === []) {
            throw ValidationException::withMessages(['restoreDirectory' => [self::NO_FILES_IN_BACKUP]]);
        }
    }

    /**
     * The backup "Restore Latest Backup" restores, and whether a restore runs
     * now: the confirmation shows this backup's date, and a REST key or an MCP
     * tool can ask the same.
     *
     * @return array{data: array<string, mixed>|null, restore_in_progress: bool}
     */
    public function latest(Application $application): array
    {
        $rows = $this->rows($application);

        return [
            'data' => self::latestRestorable($rows),
            'restore_in_progress' => self::restoreRunning($rows),
        ];
    }

    /**
     * Restore the newest restorable backup, as the old one-click "Restore
     * Latest Backup" did: refused while any restore runs or when no backup
     * qualifies; the files replace the current ones unless the part flags pick
     * less. The caller names the backup it confirmed (`backupId`) and is
     * refused when a newer one has become the latest since.
     *
     * @param  array<string, mixed>  $params  validated RestoreLatestBackupRequest
     * @return array<string, mixed> the restored backup, presented
     *
     * @throws ValidationException
     */
    public function restoreLatest(Application $application, array $params): array
    {
        $rows = $this->rows($application);
        self::assertNoRestoreRunning($rows);

        $latest = self::latestRestorable($rows);
        if ($latest === null) {
            throw ValidationException::withMessages([self::NO_BACKUP_TO_RESTORE]);
        }

        $id = Payload::int($latest['id']) ?? 0;
        $confirmed = Payload::int($params['backupId'] ?? null);
        if ($confirmed !== null && $confirmed !== $id) {
            throw ValidationException::withMessages(['backupId' => [self::LATEST_BACKUP_CHANGED]]);
        }

        $restore = [
            'restoreDirectory' => (bool) $latest['directory'],
            'restoreDatabase' => (bool) $latest['database'],
            'deleteExistingFiles' => (bool) $latest['directory'],
        ];
        // The by-id route's part flags, when given, pick what is restored here
        // too. restore() refuses a body that picks neither.
        if (array_key_exists('restoreDirectory', $params) || array_key_exists('restoreDatabase', $params)) {
            $restore['restoreDirectory'] = (bool) ($params['restoreDirectory'] ?? false);
            $restore['restoreDatabase'] = (bool) ($params['restoreDatabase'] ?? false);
            $restore['deleteExistingFiles'] = $restore['restoreDirectory'];
        }
        if (array_key_exists('deleteExistingFiles', $params) && $params['deleteExistingFiles'] !== null) {
            $restore['deleteExistingFiles'] = (bool) $params['deleteExistingFiles'];
        }
        if (array_key_exists('confirm', $params)) {
            $restore['confirm'] = (bool) $params['confirm'];
        }
        $this->restore($application, $id, $restore, $latest);

        // The row was read before the restore: answer the restore it just
        // queued, not the previous one's `finished`.
        $latest['async_status'] = ['restore' => 'in_progress'] + Payload::object($latest['async_status'] ?? null);

        return $latest;
    }

    /**
     * The newest backup that can be restored: completed with items, not being
     * removed or left half-removed, and holding files or databases.
     *
     * @param  list<array<string, mixed>>  $rows  presented backups
     * @return array<string, mixed>|null
     */
    private static function latestRestorable(array $rows): ?array
    {
        $latest = null;
        foreach ($rows as $row) {
            $status = Payload::object($row['async_status'] ?? null);
            $delete = Payload::nullableString($status['delete'] ?? null);
            if (Payload::nullableString($status['create'] ?? null) !== 'finished'
                || in_array($delete, [...self::RUNNING, 'failed'], true)
                || Payload::objects($row['items'] ?? null) === []
                || (! $row['directory'] && ! $row['database'])) {
                continue;
            }
            if ($latest === null || self::newer($row, $latest)) {
                $latest = $row;
            }
        }

        return $latest;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $than
     */
    private static function newer(array $row, array $than): bool
    {
        $date = Payload::int($row['date'] ?? null) ?? 0;
        $thanDate = Payload::int($than['date'] ?? null) ?? 0;

        return $date === $thanDate
            ? (Payload::int($row['id'] ?? null) ?? 0) > (Payload::int($than['id'] ?? null) ?? 0)
            : $date > $thanDate;
    }

    /**
     * @param  list<array<string, mixed>>  $rows  presented backups
     *
     * @throws ValidationException while a restore of the project is queued or running
     */
    private static function assertNoRestoreRunning(array $rows): void
    {
        if (self::restoreRunning($rows)) {
            throw ValidationException::withMessages([self::RESTORE_IN_PROGRESS]);
        }
    }

    /**
     * Whether a restore of any of the backups is queued or running.
     *
     * @param  list<array<string, mixed>>  $rows  presented backups
     */
    private static function restoreRunning(array $rows): bool
    {
        foreach ($rows as $row) {
            $restore = Payload::nullableString(Payload::object($row['async_status'] ?? null)['restore'] ?? null);
            if (in_array($restore, self::RUNNING, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delete a backup. A backup the Engine is still writing (`running`, the
     * old `in_progress`) is refused with the old key-0 text before any delete call.
     */
    public function delete(Application $application, int $backupId): void
    {
        $api = new BackupsApi($application->engine());
        $current = $api->show($application->engineProject(), $backupId);
        if (($this->asyncStatus($current)['create'] ?? null) === 'in_progress' && ! self::createTaskEnded($application, $current)) {
            throw ValidationException::withMessages([self::CANNOT_DELETE_BACKUP]);
        }

        $snapshot = $this->present($current);
        $backup = $api->delete($application->engineProject(), $backupId);

        $this->watch($application, $backup, 'delete', $snapshot);
    }

    /**
     * Whether the Engine task that writes a `running` backup has ended: a
     * worker killed mid-backup leaves the row `running` after the Engine
     * retired its task. Unknown counts as still running.
     *
     * @param  array<string, mixed>  $backup  the Engine's backup row
     */
    private static function createTaskEnded(Application $application, array $backup): bool
    {
        $status = Payload::object($backup['async_status'] ?? null);
        $taskId = Payload::int($status['backup_task_id'] ?? null) ?? Payload::int($status['task_id'] ?? null);
        if ($taskId === null || $taskId <= 0) {
            return false;
        }

        try {
            $task = $application->engine()->task($taskId);
        } catch (EngineException) {
            return false;
        }

        return in_array(Payload::string($task['status'] ?? ''), ['completed', 'failed', 'cancelled'], true);
    }

    /**
     * The stored backup item, streamed; the caller copies the Engine status and
     * headers.
     */
    public function download(Application $application, int $backupId, int $itemId, ?string $range = null): Response
    {
        return (new BackupsApi($application->engine()))->download($application->engineProject(), $backupId, $itemId, $range);
    }

    /**
     * The project's automatic-backup settings, mapped from the Engine's one schedule.
     *
     * `store_configured` says whether the project has a backup store to use;
     * on an Engine error the key is omitted. A project without a schedule
     * answers `never` with the panel's default cron for it
     * ({@see DefaultBackupSchedule}), so the dialog opens at that time.
     *
     * @return array{location: null, frequency: string, cron_frequency: string|null, cron_minute: string, cron_hour: string, cron_day_of_month: string, cron_day_of_week: string, rotation: null, store_configured?: bool}
     */
    public function automaticBackup(Application $application): array
    {
        $schedule = (new BackupsApi($application->engine()))->schedule($application->engineProject());
        $presented = $schedule === null ? $this->startingSchedule($application) : $this->presentSchedule($schedule);
        $this->details->rememberSchedule($application, $presented['frequency'] !== 'never');

        try {
            $presented['store_configured'] = $this->destination->containerFor($application) !== null;
        } catch (EngineException) {
            // Omitted: the card still shows the schedule.
        }

        return $presented;
    }

    /**
     * Create/replace/remove the automatic-backup schedule. `never` removes it;
     * the other frequencies build the Engine's UTC cron, with the destination's
     * `keep_last` (the Engine's default 7 unless the paid edition's container
     * or plan sets the automatic-backup limit).
     *
     * @param  array<string, mixed>  $params  validated AutomaticBackupRequest
     */
    public function updateAutomaticBackup(Application $application, array $params): void
    {
        $api = new BackupsApi($application->engine());
        $frequency = Payload::string($params['frequency'] ?? '');

        if ($frequency === 'never') {
            $api->deleteSchedule($application->engineProject());
            $this->details->rememberSchedule($application, false);

            return;
        }

        $cron = $this->cronFor($frequency, $params);
        if ($cron === null || ! CronExpression::isValidExpression($cron)) {
            throw ValidationException::withMessages([self::INVALID_FREQUENCY]);
        }
        $parts = (new CronExpression($cron))->getParts();
        // A schedule given only as `cron_frequency` must be the frequency it is sent with.
        if ($frequency !== 'custom' && $this->frequencyOf($parts) !== $frequency) {
            throw ValidationException::withMessages([self::INVALID_FREQUENCY]);
        }
        if ($frequency === 'monthly' && (int) $parts[2] > self::MAX_MONTH_DAY) {
            throw ValidationException::withMessages(['cron_day_of_month' => [self::MONTH_DAY_OVER_28]]);
        }

        $schedule = [
            'container' => $this->container($application),
            'cron' => $cron,
        ];
        $keepLast = $this->destination->keepLastFor($application);
        if ($keepLast !== null) {
            $schedule['keep_last'] = $keepLast;
        }
        $api->updateSchedule($application->engineProject(), $schedule);
        $this->details->rememberSchedule($application, true);
    }

    public function refreshDetails(Application $application): void
    {
        $this->list($application);
        $schedule = (new BackupsApi($application->engine()))->schedule($application->engineProject());
        $presented = $schedule === null ? $this->startingSchedule($application) : $this->presentSchedule($schedule);
        $this->details->rememberSchedule($application, $presented['frequency'] !== 'never');
    }

    /**
     * One `GET backups` row in the old `BackupResource` shape: `date` is unix
     * seconds, `size` is bytes, `type` is manual/automatic and `async_status`
     * maps the Engine's `backup`/`restore`/`delete` keys to the CA's
     * `create`/`restore`/`delete`.
     *
     * `parts` is what the backup really holds (`files`, `volumes`, `databases`
     * names); null while it is not completed or when no item has a known type,
     * so the CA falls back to `directory`/`database`.
     *
     * `encryption` is how the manifest is protected ({@see BackupEncryption}):
     * `{state, cipher, key_fingerprint, readable}`, `readable` false when the
     * server does not hold the key; null from an Engine that does not say.
     *
     * @param  array<string, mixed>  $backup
     * @return array<string, mixed>
     */
    public function present(array $backup): array
    {
        $contents = Payload::object($backup['contents'] ?? null);
        $directory = (bool) ($contents['files'] ?? true);
        $database = (bool) ($contents['databases'] ?? true);

        $items = [];
        $hasFiles = false;
        $volumes = [];
        $databases = [];
        foreach (Payload::objects($backup['items'] ?? null) as $item) {
            // Each item reports only its own contents (Engine `details.type`);
            // the backup-level flags are not copied onto every item.
            $details = Payload::object($item['details'] ?? null);
            $type = Payload::nullableString($details['type'] ?? null);
            $name = Payload::nullableString($details['name'] ?? null);
            if ($type === 'files') {
                $hasFiles = true;
            } elseif ($type === 'volume' && $name !== null) {
                $volumes[] = $name;
            } elseif ($type === 'database' && $name !== null) {
                $databases[] = $name;
            }
            $items[] = [
                'id' => Payload::int($item['id'] ?? null) ?? 0,
                'directory' => $type === 'files',
                'database' => $type === 'database',
                'type' => $type,
                'name' => $name,
            ];
        }

        $engineStatus = Payload::nullableString(Payload::object($backup['async_status'] ?? null)['backup'] ?? null);
        $recognised = $hasFiles || $volumes !== [] || $databases !== [];
        $parts = ! $recognised || ($engineStatus !== null && $engineStatus !== '' && $engineStatus !== 'completed')
            ? null
            : ['files' => $hasFiles, 'volumes' => $volumes, 'databases' => $databases];

        // The flags are what the backup was asked to hold until its parts are
        // known, then what it holds.
        if ($parts !== null) {
            $directory = $directory && ($hasFiles || $volumes !== []);
            $database = $database && $databases !== [];
        }

        return [
            'id' => Payload::int($backup['id'] ?? null),
            'type' => Payload::nullableString($backup['kind'] ?? null) === 'scheduled' ? 'automatic' : 'manual',
            // An Engine's backups are all full; a control-panel server's say which they are.
            'mode' => Payload::nullableString($backup['mode'] ?? null) === 'incremental' ? 'incremental' : 'full',
            'convert_from_id' => Payload::int($backup['convert_from_id'] ?? null),
            'name' => null,
            'size' => Payload::int($backup['size_bytes'] ?? null) ?? 0,
            'version' => null,
            'date' => $this->timestamp($backup['created_at'] ?? null),
            'note' => Payload::nullableString($backup['note'] ?? null),
            // Why a backup failed; a failed row otherwise answers only
            // `async_status.create: failed`. A control panel's own words read as
            // the client can act on them; the Admin API keeps them.
            'error' => self::reason(Payload::nullableString($backup['error'] ?? null)),
            'directory' => $directory,
            'database' => $database,
            'parts' => $parts,
            'async_status' => $this->asyncStatus($backup),
            'items' => $items,
            'encryption' => BackupEncryption::present($backup),
        ];
    }

    /**
     * The default old `AutomaticBackupResource` (frequency `never`), used when
     * the project has no Engine schedule yet.
     *
     * @return array{location: null, frequency: string, cron_frequency: string|null, cron_minute: string, cron_hour: string, cron_day_of_month: string, cron_day_of_week: string, rotation: null}
     */
    public static function defaultSchedule(): array
    {
        return [
            'location' => null,
            'frequency' => 'never',
            'cron_frequency' => null,
            'cron_minute' => '0',
            'cron_hour' => '0',
            'cron_day_of_month' => '1',
            'cron_day_of_week' => '0',
            'rotation' => null,
        ];
    }

    /**
     * The old `AutomaticBackupResource` of a project without a schedule:
     * frequency `never` with the cron the panel would give the project
     * ({@see DefaultBackupSchedule}), so the dialog opens at that time.
     *
     * @return array{location: null, frequency: string, cron_frequency: string|null, cron_minute: string, cron_hour: string, cron_day_of_month: string, cron_day_of_week: string, rotation: null}
     */
    private function startingSchedule(Application $application): array
    {
        $cron = $this->startingSchedule->cronFor($application);
        if ($cron === null || ! CronExpression::isValidExpression($cron)) {
            return self::defaultSchedule();
        }

        $presented = $this->presentSchedule(['cron' => $cron]);
        $presented['frequency'] = 'never';
        $presented['cron_frequency'] = null;

        return $presented;
    }

    /** Why a backup failed, as the client reads it ({@see EngineText::forClient()}). */
    private static function reason(?string $error): ?string
    {
        return $error === null || $error === '' ? $error : EngineText::forClient($error);
    }

    /**
     * @param  array<string, mixed>  $schedule  Engine `BackupScheduleResource`
     * @return array{location: null, frequency: string, cron_frequency: string|null, cron_minute: string, cron_hour: string, cron_day_of_month: string, cron_day_of_week: string, rotation: null}
     */
    private function presentSchedule(array $schedule): array
    {
        $cron = Payload::string($schedule['cron'] ?? '');
        $parts = CronExpression::isValidExpression($cron)
            ? (new CronExpression($cron))->getParts()
            : ['0', '0', '1', '*', '0'];

        return [
            'location' => null,
            'frequency' => $this->frequencyOf($parts),
            'cron_frequency' => $cron === '' ? null : $cron,
            'cron_minute' => $parts[0],
            'cron_hour' => $parts[1],
            'cron_day_of_month' => $parts[2],
            // Sunday is `0` or `7` in a cron; the dialog and the PUT know `0`-`6` only.
            'cron_day_of_week' => $parts[4] === '7' ? '0' : $parts[4],
            'rotation' => null,
        ];
    }

    /**
     * The old frequency word from the cron fields: a wildcard day-of-month and
     * day-of-week is daily, a set day-of-week is weekly, a set day-of-month is
     * monthly. Only a cron at one minute of one hour with at most one single
     * day set can be built again by the PUT; anything else (an hourly cron, a
     * weekday range) is custom.
     *
     * @param  array<int|string, string>  $parts  cron parts (`minute hour dom month dow`)
     */
    private function frequencyOf(array $parts): string
    {
        $minute = $parts[0] ?? '*';
        $hour = $parts[1] ?? '*';
        $dayOfMonth = $parts[2] ?? '*';
        $month = $parts[3] ?? '*';
        $dayOfWeek = $parts[4] ?? '*';

        if (! ctype_digit($minute) || ! ctype_digit($hour) || $month !== '*') {
            return 'custom';
        }

        if ($dayOfWeek !== '*' && $dayOfMonth === '*' && ctype_digit($dayOfWeek)) {
            return 'weekly';
        }
        if ($dayOfMonth !== '*' && $dayOfWeek === '*' && ctype_digit($dayOfMonth)) {
            return 'monthly';
        }
        if ($dayOfMonth === '*' && $dayOfWeek === '*') {
            return 'daily';
        }

        return 'custom';
    }

    /**
     * The Engine cron for an old frequency. The CA's `cron_hour`/`cron_minute`
     * are UTC (the modal converts for display), so they go in directly.
     *
     * @param  array<string, mixed>  $params
     */
    private function cronFor(string $frequency, array $params): ?string
    {
        // A caller may send the schedule as `cron_frequency` alone (the GET's own field).
        $cron = Payload::nullableString($params['cron_frequency'] ?? null);
        if ($frequency !== 'custom' && $cron !== null && trim($cron) !== '' && ! self::sendsCronFields($params)) {
            return trim($cron);
        }

        $minute = $this->cronPart($params['cron_minute'] ?? null, '0');
        $hour = $this->cronPart($params['cron_hour'] ?? null, '0');

        return match ($frequency) {
            'daily' => "{$minute} {$hour} * * *",
            'weekly' => "{$minute} {$hour} * * ".$this->cronPart($params['cron_day_of_week'] ?? null, '0'),
            'monthly' => "{$minute} {$hour} ".$this->cronPart($params['cron_day_of_month'] ?? null, '1').' * *',
            'custom' => Payload::nullableString($params['cron_frequency'] ?? null),
            default => null,
        };
    }

    /**
     * Whether any of the schedule's own fields is sent: they win over a `cron_frequency` sent beside them, which the
     * Client Area's dialog sends unchanged from the GET.
     *
     * @param  array<string, mixed>  $params
     */
    private static function sendsCronFields(array $params): bool
    {
        foreach (['cron_minute', 'cron_hour', 'cron_day_of_month', 'cron_day_of_week'] as $field) {
            if (($params[$field] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A cron field as a decimal string, or the fallback when absent.
     */
    private function cronPart(mixed $value, string $fallback): string
    {
        $int = Payload::int($value);

        return $int === null ? $fallback : (string) $int;
    }

    /**
     * The Engine container the project's backups go to ({@see BackupDestination}:
     * the first Engine container, or the paid Admin Area's container rules);
     * none is the documented refusal.
     */
    private function container(Application $application): string
    {
        $container = $this->destination->containerFor($application);
        if ($container === null || $container === '') {
            throw ValidationException::withMessages([self::NO_CONTAINER_REFUSAL]);
        }

        return $container;
    }

    /**
     * Dispatch the watcher for the `202` task the Engine recorded on the backup
     * (`async_status.task_id`), with the old `user.instance.backup.*` types.
     *
     * @param  array<string, mixed>  $backup
     * @param  array<string, mixed>  $snapshot
     */
    private function watch(Application $application, array $backup, string $action, array $snapshot = [], ?string $siteHost = null, bool $restoresFiles = false): void
    {
        $taskId = Payload::int(Payload::object($backup['async_status'] ?? null)['task_id'] ?? null);
        if ($taskId === null) {
            // No watcher will end the restore's mark.
            if ($action === 'restore') {
                ProjectReplaceMark::end($application->id);
            }

            return;
        }

        WatchBackupTaskJob::dispatch(
            $application->id,
            $taskId,
            Payload::int($backup['id'] ?? null) ?? 0,
            $action,
            "user.instance.backup.{$action}_finished",
            "user.instance.backup.{$action}_failed",
            $snapshot === [] ? $this->present($backup) : $snapshot,
            siteHost: $siteHost,
            restoresFiles: $restoresFiles,
        )->onConnection('database');
    }

    /**
     * @param  array<string, mixed>  $backup
     * @return array<string, string>
     */
    private function asyncStatus(array $backup): array
    {
        $status = Payload::object($backup['async_status'] ?? null);
        $out = [];
        foreach (['backup' => 'create', 'restore' => 'restore', 'delete' => 'delete'] as $engine => $ca) {
            $value = Payload::nullableString($status[$engine] ?? null);
            if ($value === null || $value === '') {
                continue;
            }
            $out[$ca] = match ($value) {
                'completed' => 'finished',
                'running' => 'in_progress',
                default => $value,
            };
        }

        return $out;
    }

    /**
     * The Engine ISO-8601 `created_at` as unix seconds (the CA appends `000`).
     */
    private function timestamp(mixed $value): ?int
    {
        $string = Payload::nullableString($value);
        if ($string === null || $string === '') {
            return null;
        }

        $parsed = strtotime($string);

        return $parsed === false ? null : $parsed;
    }
}
