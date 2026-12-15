<?php

namespace PanelAlpha\EngineClient\Api;

use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\Support\BackupKeyRetry;
use PanelAlpha\EngineClient\Support\Payload;
use PanelAlpha\EngineClient\Support\StoredBackup;

/**
 * The project backups a backup store holds, read from the store itself by
 * their manifests (Engine 2.5.0, {@see EngineFeatures::BACKUP_SOURCE_STORED}),
 * so a backup another Engine wrote can become a project here
 * ({@see ProjectsApi::createFromStoredBackup()},
 * {@see ProjectsApi::attachStoredBackup()}).
 *
 * The Engine resolves `[<prefix>/]<project>/<backup id>/` under the
 * container's own prefix, so the container must point at the location and
 * prefix the writing Engine backs up into. Only a backup with a
 * `manifest.json` (Engine 2.5.0+) is found. Read-only: a backup is deleted on
 * the Engine that wrote it. Unscoped tokens only (403 otherwise).
 *
 * Engine: core/app/Http/Controllers/StoredBackupController.php:53 (index), :98 (show);
 * core/routes/api.php:515-516.
 */
final class StoredBackupsApi
{
    public function __construct(private readonly EngineClient $engine) {}

    /** Whether this Engine has these routes and the `backup` source. */
    public function available(): bool
    {
        return EngineFeatures::supports($this->engine, EngineFeatures::BACKUP_SOURCE_STORED);
    }

    /**
     * The backups in the store that have a manifest, by project and backup
     * id (`GET /backup-containers/{container}/stored-backups[?project=]`):
     * `project`, `backup`, `created_at`, `kind`, `contents {files,
     * databases}`, `size_bytes`, `runtime` (`container` / `php_hosting`),
     * `encryption` (null or `{cipher, key_fingerprint, readable}`,
     * {@see StoredBackup::encryptionOf()}).
     * Templates are not listed. One whose manifest this Engine does not take
     * is listed with `error` (`manifest_invalid` or
     * `manifest_schema_unsupported`) and nulls. The Engine lists the store and
     * reads one manifest per backup, so name `$project` on a large store.
     *
     * Refusals: 404 for a container this Engine does not have, 422
     * `project_name_invalid`, 502 `store_unreachable`.
     *
     * Engine: core/app/Lib/Backup/Stored/ProjectBackupCatalog.php:29 -> list, :86 -> entry.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int|string $container, ?string $project = null): array
    {
        $query = $project !== null && $project !== '' ? ['project' => $project] : [];

        return Payload::objects($this->engine->get('backup-containers/'.rawurlencode((string) $container).'/stored-backups', $query)->json('data'));
    }

    /**
     * One backup, read from its manifest (`GET
     * /backup-containers/{container}/stored-backups/{project}/{backup}`): the
     * `manifest` (without its secret values: `{"hidden": true}` or, sealed
     * with a backup key, `{"encrypted": true}` in their place), `encryption`
     * (null or `{cipher, key_fingerprint, readable}`), `items_present`,
     * `missing`, and whether a project can be made from it (`restorable`, else
     * `refusal {code, message}`: `backup_key_mismatch`, `backup_not_whole`,
     * `manifest_incomplete`, `backup_items_missing`). A backup sealed with a
     * key this Engine lacks is read once more after the host supplied the key
     * ({@see BackupKeyRetry}).
     *
     * Refusals: 404 `stored_backup_not_found` (no manifest, or an unknown
     * container), 422 `manifest_invalid` or `manifest_schema_unsupported`, 502
     * `store_unreachable`. Only item sizes are checked here; a damaged item
     * fails the restore (`checksum_mismatch`).
     *
     * Engine: core/app/Lib/Backup/Stored/ProjectBackupCatalog.php:49 -> find,
     * core/app/Lib/Backup/Stored/StoredBackup.php:59 (refusal), :122 (toArray).
     */
    public function inspect(int|string $container, string $project, int $backup): StoredBackup
    {
        $path = 'backup-containers/'.rawurlencode((string) $container).'/stored-backups/'.rawurlencode($project).'/'.$backup;

        $stored = StoredBackup::fromEngine(Payload::object($this->engine->get($path)->json('data')));
        // Sealed with a backup key this Engine lacks: the host may hold it (BackupKeyRetry), then the answer changes.
        $missing = $stored->missingKey();
        if ($missing !== null && BackupKeyRetry::supply($this->engine, $missing)) {
            return StoredBackup::fromEngine(Payload::object($this->engine->get($path)->json('data')));
        }

        return $stored;
    }

    /**
     * The `source` object of {@see ProjectsApi::createFromStoredBackup()} and
     * {@see ProjectsApi::attachStoredBackup()}: a backup is named by its
     * store, its project and its id alone, never by a path.
     *
     * Engine: core/app/Lib/Backup/Stored/ProjectBackupLocation.php:71 (source).
     *
     * @return array{type: string, container: int|string, project: string, backup: int}
     */
    public static function source(int|string $container, string $project, int $backup): array
    {
        return ['type' => 'backup', 'container' => $container, 'project' => $project, 'backup' => $backup];
    }
}
