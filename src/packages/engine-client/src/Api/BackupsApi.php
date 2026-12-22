<?php

namespace PanelAlpha\EngineClient\Api;

use Illuminate\Http\Client\Response;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\Payload;
use PanelAlpha\EngineClient\Support\ProjectCreateBody;

/**
 * The Engine's backup endpoints:
 * project backups, their items, the download stream, the backup containers and
 * the one automatic-backup schedule.
 *
 * Engine: core/app/Http/Controllers/User/BackupController.php:54 (index),
 * :93 (store), :137 (show), :185 (restore), :324 (destroy), :366 (download);
 * core/app/Http/Controllers/User/BackupScheduleController.php:31 (show),
 * :67 (update), :107 (destroy); core/app/Http/Controllers/BackupContainerController.php:45
 * (index), :94 (store), :142 (update), :223 (destroy), :285 (test). Routes:
 * core/routes/api.php:183-192, :322, the container writes :333-337.
 */
final class BackupsApi
{
    public function __construct(private readonly EngineClient $engine) {}

    /**
     * The Engine's backup containers (global, not per project), ordered by name.
     * A container's `default` flag marks the store a client that chooses none
     * should use; an Engine before 2.3 sends no such key.
     *
     * @return list<array<string, mixed>>
     */
    public function containers(): array
    {
        return Payload::objects($this->engine->get('backup-containers')->json('data'));
    }

    /**
     * Create a backup container (Engine `POST /backup-containers`). `name` is
     * unique on the Engine; `credentials` are required for every driver but
     * `local` (S3: access_key_id, secret_access_key, region, endpoint,
     * use_path_style_endpoint; FTP/FTPS/SFTP: host, username, password, port,
     * and for SFTP private_key, passphrase). Answers the Engine's
     * `BackupContainerResource` (`id`, `name`, `driver`, `location`,
     * `default`, `has_credentials`, timestamps); a refused field is an Engine
     * 422.
     *
     * Engine: core/app/Http/Controllers/BackupContainerController.php:79 (store),
     * core/app/Http/Requests/BackupContainerStoreRequest.php:22-29.
     *
     * @param  array{name: string, driver: 'local'|'s3'|'ftp'|'ftps'|'sftp', location: string, credentials?: array<string, string|int|bool>|null, read_only?: bool}  $params
     * @return array<string, mixed>
     */
    public function createContainer(array $params): array
    {
        return Payload::object($this->engine->post('backup-containers', $params)->json('data'));
    }

    /**
     * Whether this Engine takes `read_only` on a backup container
     * ({@see EngineFeatures::BACKUP_CONTAINER_READ_ONLY}).
     */
    public function marksContainersReadOnly(): bool
    {
        return EngineFeatures::supports($this->engine, EngineFeatures::BACKUP_CONTAINER_READ_ONLY);
    }

    /**
     * The fields that make a container read-only, for {@see createContainer()}
     * and {@see updateContainer()}: `read_only: true` where the Engine takes it,
     * nothing on an Engine that would refuse the unknown field. Writes into a
     * read-only store answer 409 `backup_container_read_only`.
     *
     * Engine: core/app/Http/Controllers/BackupContainerController.php:85 (store),
     * :130 (update), core/app/Models/BackupContainer.php:144-150 (assertWritable).
     *
     * @return array{read_only?: true}
     */
    public function readOnlyFields(): array
    {
        return $this->marksContainersReadOnly() ? ['read_only' => true] : [];
    }

    /**
     * Whether a container the Engine returned is read-only.
     *
     * @param  array<string, mixed>  $container
     */
    public static function isReadOnly(array $container): bool
    {
        return ($container['read_only'] ?? false) === true;
    }

    /**
     * Change a backup container (Engine `PUT /backup-containers/{id}`); only
     * the fields sent change, and sent `credentials` replace the stored ones.
     *
     * Engine: core/app/Http/Controllers/BackupContainerController.php:122 (update).
     * `default: true` makes it the Engine's default store (clears the flag on the others).
     * Engine: core/app/Http/Requests/BackupContainerUpdateRequest.php:31-37 -> rules
     *
     * @param  array{name?: string, driver?: 'local'|'s3'|'ftp'|'ftps'|'sftp', location?: string, credentials?: array<string, string|int|bool>|null, default?: bool, read_only?: bool}  $params
     * @return array<string, mixed>
     */
    public function updateContainer(int $id, array $params): array
    {
        return Payload::object($this->engine->put("backup-containers/{$id}", $params)->json('data'));
    }

    /**
     * Delete a backup container (Engine `DELETE /backup-containers/{id}`).
     * A container a schedule uses is the Engine's 409 (`container_in_use`).
     * One that still holds backups is its 409 `container_has_backups`, unless
     * `$deleteBackups` asks the Engine to delete them with it: they go for
     * good (a background task, answered 202), so only an administrator's
     * explicit choice sets it. A read-only store's backups are never deleted
     * (409 `backup_container_read_only`).
     *
     * Engine: core/app/Http/Controllers/BackupContainerController.php:223-250 (destroy, `delete_backups` from the query).
     *
     * @return int|null the Engine task that deletes the container and its backups; null when it is already gone
     */
    public function deleteContainer(int $id, bool $deleteBackups = false): ?int
    {
        $response = $this->engine->send('DELETE', "backup-containers/{$id}", $deleteBackups ? ['query' => ['delete_backups' => 1]] : []);

        return $response->status() === 202 ? Payload::int($response->json('task_id')) : null;
    }

    /**
     * Write and remove a probe object in the container's storage (Engine
     * `POST /backup-containers/{id}/test`): `{data:{ok:true}}`, or the Engine's
     * 422 `{message}` with the storage's own error.
     *
     * Engine: core/app/Http/Controllers/BackupContainerController.php:251-264 (test).
     */
    public function testContainer(int $id): void
    {
        $this->engine->post("backup-containers/{$id}/test");
    }

    /**
     * A project's backups, newest first (Engine `BackupCollection` → `data`).
     * On an Engine that records it, each row (and {@see show()}'s, and each
     * of {@see kept()}) carries `encryption`: how the manifest's secret
     * values are sealed, read with {@see \PanelAlpha\EngineClient\Support\BackupEncryption::ofRow()}.
     *
     * Engine: core/app/Http/Controllers/User/BackupController.php:54 (index), :137 (show),
     * core/app/Http/Resources/BackupResource.php:27 (`encryption`).
     *
     * @return list<array<string, mixed>>
     */
    public function list(EngineProject $project): array
    {
        return Payload::objects($this->engine->get($project->enginePath('backups'))->json('data'));
    }

    /**
     * The backups of several projects of this Engine, several reads at once: the
     * Engine lists them per project only. A project whose read failed has
     * the exception {@see list()} would have thrown.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, EngineProject>  $projects
     * @return array<TKey, list<array<string, mixed>>|EngineException|EngineValidationException>
     */
    public function listMany(array $projects): array
    {
        $paths = array_map(static fn (EngineProject $project): string => $project->enginePath('backups'), $projects);

        return array_map(
            static fn (Response|EngineException|EngineValidationException $answer): array|EngineException|EngineValidationException => $answer instanceof Response ? Payload::objects($answer->json('data')) : $answer,
            $this->engine->getMany($paths),
        );
    }

    /**
     * Start a backup (Engine `POST /projects/{u}/backups`, 202). `container` is
     * the Engine container id or name; `files`/`databases` default to true.
     * `convert_from` is not an Engine field: only a control-panel server takes
     * it (a full backup made of that incremental one).
     *
     * @param  array{container: string, files?: bool, databases?: bool, note?: string|null, convert_from?: int}  $params
     * @return array<string, mixed>
     */
    public function create(EngineProject $project, array $params): array
    {
        return Payload::object($this->engine->post($project->enginePath('backups'), $params)->json('data'));
    }

    /**
     * One backup (Engine `GET /projects/{u}/backups/{id}`).
     *
     * @return array<string, mixed>
     */
    public function show(EngineProject $project, int $id): array
    {
        return Payload::object($this->engine->get($project->enginePath("backups/{$id}"))->json('data'));
    }

    /**
     * Restore a backup (Engine `POST /projects/{u}/backups/{id}/restore`, 202).
     * `confirm` is always true; `only`/`exclude` narrow what is restored and
     * `delete_existing_files` swaps the home for the restored copy.
     *
     * @param  array{confirm: bool, only?: array<string, mixed>, exclude?: array<string, mixed>, delete_existing_files?: bool}  $params
     * @return array<string, mixed>
     */
    public function restore(EngineProject $project, int $id, array $params): array
    {
        return Payload::object($this->engine->post($project->enginePath("backups/{$id}/restore"), $params)->json('data'));
    }

    /**
     * Restore a backup into a new project `new_username` in an Engine task
     * (Engine `POST /projects/{u}/backups/{id}/restore-into`, 202, Engine 2.4.0);
     * the source project and its backups stay as they were. Answers the new
     * project's `UserResource`, the `task_id` and whether `$limits` went with
     * the call (`limits_applied`).
     *
     * `$limits` use the flat create's spelling. Only an Engine that
     * {@see self::takesRestoreLimits()} gets them (as the `limits` and
     * `settings` groups); an older one would ignore them, so the caller sets
     * them afterwards.
     *
     * A 2.4.0 Engine restores only a container backup with no database besides
     * the application's; one that {@see self::restoresClassic()} takes the
     * others too. Refusals: 422 `restore_into_unsupported`,
     * `restore_into_other_databases`, `restore_into_database_unsupported`,
     * `backup_exceeds_disk_limit`; 409 `database_exists`, `backup_not_completed`.
     *
     * Engine: core/app/Http/Controllers/User/BackupController.php:281 (restoreInto),
     * core/app/Http/Requests/BackupRestoreIntoRequest.php:51 (rules),
     * core/app/Lib/Project/ProjectRestore.php:61 (assertFitsDiskLimit),
     * core/app/System/Project/Backup/RestoredDatabases.php:37-42.
     *
     * @param  array{new_username: string, domain?: string, email?: string}  $params
     * @param  array<string, mixed>  $limits
     * @return array{project: array<string, mixed>, task_id: int|null, limits_applied: bool}
     */
    public function restoreInto(EngineProject $project, int $id, array $params, array $limits = []): array
    {
        return $this->restoreIntoPath($project->enginePath("backups/{$id}/restore-into"), $params, $limits);
    }

    /**
     * Whether this Engine's restore-into takes the new project's limits and
     * settings ({@see EngineFeatures::BACKUP_RESTORE_INTO}).
     */
    public function takesRestoreLimits(): bool
    {
        return EngineFeatures::supports($this->engine, EngineFeatures::BACKUP_RESTORE_INTO);
    }

    /**
     * Whether this Engine restores a PHP hosting (WordPress) backup, or a
     * container backup with more databases than its application's, into a
     * new project ({@see EngineFeatures::BACKUP_RESTORE_INTO_CLASSIC}).
     */
    public function restoresClassic(): bool
    {
        return EngineFeatures::supports($this->engine, EngineFeatures::BACKUP_RESTORE_INTO_CLASSIC);
    }

    /**
     * Whether a project delete on this Engine can keep its backups, and
     * {@see self::kept()} lists them ({@see EngineFeatures::BACKUP_KEEP_ON_DELETE}).
     * A delete asks to keep them only where the Engine also restores them
     * ({@see ProjectsApi::keepsBackupsOnDelete()}).
     */
    public function keepsBackupsOnDelete(): bool
    {
        return EngineFeatures::supports($this->engine, EngineFeatures::BACKUP_KEEP_ON_DELETE);
    }

    /**
     * How many days this Engine keeps a deleted project's backups, counted
     * from the delete (Engine `GET /system/backup-settings`
     * `deleted_project_backup_days`: 0 keeps them until they are deleted, 30
     * by default). One value for the whole Engine: a project delete cannot
     * ask for another. Null where the Engine does not keep them
     * ({@see self::keepsBackupsOnDelete()}) or does not say.
     *
     * Engine: core/app/Http/Resources/BackupSettingsResource.php:18,
     * core/app/Lib/Backup/KeptBackupRetention.php:18 (DEFAULT_DAYS).
     */
    public function keptBackupDays(): ?int
    {
        if (! $this->keepsBackupsOnDelete()) {
            return null;
        }

        $days = Payload::int($this->engine->get('system/backup-settings')->json('data.deleted_project_backup_days'));

        return $days !== null && $days >= 0 ? $days : null;
    }

    /**
     * Whether this Engine makes a new project from a kept backup
     * ({@see self::restoreKeptInto()}, {@see EngineFeatures::KEPT_BACKUP_RESTORE_INTO}).
     */
    public function restoresKept(): bool
    {
        return EngineFeatures::supports($this->engine, EngineFeatures::KEPT_BACKUP_RESTORE_INTO);
    }

    /**
     * The backups project deletes kept (Engine `GET /backups/kept`, Engine
     * 2.4.1, unscoped tokens only: 403 otherwise), newest delete first,
     * narrowed to one deleted project's name when given. Each is the backup
     * resource plus `project_username`, `project_deleted_at`, `project_kind`
     * (`container`/`php_hosting`) and `expires_at` (null: kept until deleted).
     *
     * Engine: core/app/Http/Controllers/KeptBackupController.php:47 (index),
     * core/app/Http/Resources/KeptBackupResource.php:11.
     *
     * @return list<array<string, mixed>>
     */
    public function kept(?string $projectUsername = null): array
    {
        $query = $projectUsername !== null && $projectUsername !== '' ? ['project_username' => $projectUsername] : [];

        return Payload::objects($this->engine->get('backups/kept', $query)->json('data'));
    }

    /**
     * Restore a kept backup into a new project (`POST
     * /backups/kept/{id}/restore-into`, 202, Engine 2.5.0): body, refusals and
     * answer as {@see self::restoreInto()}. Only on an Engine that
     * {@see self::restoresKept()}; unscoped tokens only (403 otherwise).
     *
     * A backup no longer kept is a 404; one whose project record the Engine
     * cannot read is a 409 (`backup_without_project_record`,
     * `backup_project_record_unreadable`, `backup_without_account_config`)
     * before anything is created. A restore that fails after the 202 leaves a
     * deletable project with `details.async_status.restore` `failed`; the kept
     * backup stays either way.
     *
     * Engine: core/app/Http/Controllers/KeptBackupController.php:183 (restoreInto),
     * core/app/Http/Requests/KeptBackupRestoreIntoRequest.php:12 (the deleted project's kind),
     * core/app/Lib/Backup/DeletedProject.php:34, core/app/Lib/Project/Restore/KeptBackupSource.php:135,
     * core/app/Lib/Project/Restore/KeptBackupSource.php:156.
     *
     * @param  array{new_username: string, domain?: string, email?: string}  $params
     * @param  array<string, mixed>  $limits
     * @return array{project: array<string, mixed>, task_id: int|null, limits_applied: bool}
     */
    public function restoreKeptInto(int $id, array $params, array $limits = []): array
    {
        return $this->restoreIntoPath("backups/kept/{$id}/restore-into", $params, $limits);
    }

    /**
     * Delete a kept backup and its files in its store (Engine
     * `DELETE /backups/kept/{id}`, 202 + `task_id`; unscoped tokens only). The
     * answer has `async_status.delete` `pending`; a store that refuses the
     * delete leaves it `failed` with the reason in `error`. A backup no longer
     * kept is a 404; one in a read-only store is a 409
     * `backup_container_read_only`.
     *
     * Engine: core/app/Http/Controllers/KeptBackupController.php:109 (destroy),
     * core/app/Http/Controllers/KeptBackupController.php:106 (409 `backup_container_read_only`),
     * core/app/Lib/Backup/KeptBackupDeletion.php:21 (the store is checked first).
     *
     * @return array{backup: array<string, mixed>, task_id: int|null}
     */
    public function deleteKept(int $id): array
    {
        $response = $this->engine->delete("backups/kept/{$id}");

        return ['backup' => Payload::object($response->json('data')), 'task_id' => Payload::int($response->json('task_id'))];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $limits
     * @return array{project: array<string, mixed>, task_id: int|null, limits_applied: bool}
     */
    private function restoreIntoPath(string $path, array $params, array $limits): array
    {
        $applied = $limits !== [] && $this->takesRestoreLimits();
        if ($applied) {
            $params += ProjectCreateBody::limitGroups($limits);
        }

        try {
            $response = $this->engine->post($path, $params);
        } catch (EngineValidationException $e) {
            throw $applied ? $e->withFieldsRenamed(static fn (string $field): string => ProjectCreateBody::flatField($field, 'new_username')) : $e;
        }

        return [
            'project' => Payload::object($response->json('data')),
            'task_id' => Payload::int($response->json('task_id')),
            'limits_applied' => $applied,
        ];
    }

    /**
     * Delete a backup (Engine `DELETE /projects/{u}/backups/{id}`, 202).
     *
     * @return array<string, mixed>
     */
    public function delete(EngineProject $project, int $id): array
    {
        return Payload::object($this->engine->delete($project->enginePath("backups/{$id}"))->json('data'));
    }

    /**
     * The stored backup item, streamed (Engine
     * `GET /projects/{u}/backups/{id}/items/{item}/download`). The response
     * carries the Engine status and the Range/Content headers; the caller copies
     * them.
     */
    public function download(EngineProject $project, int $id, int $item, ?string $range = null): Response
    {
        $options = [];
        if ($range !== null && $range !== '') {
            $options['headers'] = ['Range' => $range];
        }

        return $this->engine->stream('GET', $project->enginePath("backups/{$id}/items/{$item}/download"), $options);
    }

    /**
     * The project's automatic-backup schedule, or null when it has none
     * (Engine `GET /projects/{u}/backup-schedule`).
     *
     * @return array<string, mixed>|null
     */
    public function schedule(EngineProject $project): ?array
    {
        $data = Payload::object($this->engine->get($project->enginePath('backup-schedule'))->json('data'));

        return $data === [] ? null : $data;
    }

    /**
     * Create or replace the schedule (Engine `PUT /projects/{u}/backup-schedule`).
     *
     * @param  array{container: string, cron: string, keep_last?: int, files?: bool, databases?: bool, enabled?: bool}  $params
     * @return array<string, mixed>
     */
    public function updateSchedule(EngineProject $project, array $params): array
    {
        return Payload::object($this->engine->put($project->enginePath('backup-schedule'), $params)->json('data'));
    }

    /**
     * Remove the schedule (Engine `DELETE /projects/{u}/backup-schedule`, 204).
     */
    public function deleteSchedule(EngineProject $project): void
    {
        $this->engine->delete($project->enginePath('backup-schedule'));
    }
}
