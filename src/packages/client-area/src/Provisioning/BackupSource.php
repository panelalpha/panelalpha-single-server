<?php

namespace PanelAlpha\ClientArea\Provisioning;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\KeptBackup;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\EngineClient;

/**
 * A new project made from a backup (the Engine's restore-into): a backup of a
 * live project (the project and the backup's Engine id), or a backup the
 * Engine kept when the panel deleted its project ({@see self::kept()}). The new
 * project is made on the Engine that keeps the backup, or, once another
 * Engine read the backup from the store both reach ({@see self::readOn()}), on
 * that Engine from the store (the Engine's `backup` source).
 */
final readonly class BackupSource
{
    public function __construct(
        public ?Application $project,
        public int $backupId,
        public ?KeptBackup $keptBackup = null,
        public ?StoredBackupSource $stored = null,
    ) {}

    /** The same backup as another Engine reads it from the store. */
    public function readOn(StoredBackupSource $stored): self
    {
        return new self($this->project, $this->backupId, $this->keptBackup, $stored);
    }

    /** The name the backup's project has, or had, on the Engine that wrote the backup. */
    public function projectUsername(): string
    {
        return $this->keptBackup !== null ? $this->keptBackup->project_username : (string) $this->project?->engine_username;
    }

    /** A backup of a deleted project, kept by its Engine. */
    public static function kept(KeptBackup $backup): self
    {
        return new self(null, $backup->engine_backup_id, $backup);
    }

    /** The Engine that keeps the backup, where the new project is made. */
    public function engineId(): int
    {
        return $this->keptBackup !== null ? $this->keptBackup->engine_id : (int) $this->project?->engine_id;
    }

    /**
     * The new project's row type: the source project's, else custom until the
     * WordPress probe refines it, as for a copy.
     */
    public function type(): string
    {
        return $this->project->type ?? Application::TYPE_CUSTOM;
    }

    /**
     * Restore the backup into the new project on `$engine` (the backup's):
     * `BackupsApi::restoreInto()`, or `restoreKeptInto()` for a kept backup.
     *
     * @param  array{new_username: string, domain?: string, email?: string}  $params
     * @param  array<string, mixed>  $limits  the new project's limits and settings, flat
     * @return array{project: array<string, mixed>, task_id: int|null, limits_applied: bool}
     */
    public function restoreInto(EngineClient $engine, array $params, array $limits = []): array
    {
        $backups = new BackupsApi($engine);
        if ($this->keptBackup !== null || $this->project === null) {
            return $backups->restoreKeptInto($this->backupId, $params, $limits);
        }

        return $backups->restoreInto($this->project->engineProject(), $this->backupId, $params, $limits);
    }
}
