<?php

namespace PanelAlpha\ClientArea\Provisioning;

use PanelAlpha\EngineClient\Api\StoredBackupsApi;
use PanelAlpha\EngineClient\Support\StoredBackup;

/**
 * A backup as another Engine than the one that wrote it reads it from a
 * backup store: the reading Engine, its container that points at the writing
 * Engine's folder, and the backup as that Engine inspected it (restorable,
 * with what its manifest records). The Engine's `backup` source names it
 * ({@see self::source()}).
 */
final readonly class StoredBackupSource
{
    public function __construct(
        public int $engineId,
        public int $containerId,
        public StoredBackup $backup,
    ) {}

    /**
     * @return array{type: string, container: int|string, project: string, backup: int}
     */
    public function source(): array
    {
        return StoredBackupsApi::source($this->containerId, $this->backup->project, $this->backup->backup);
    }

    /**
     * What the job that follows the restore needs to read the backup again.
     *
     * @return array{container: int, project: string, backup: int}
     */
    public function reference(): array
    {
        return ['container' => $this->containerId, 'project' => $this->backup->project, 'backup' => $this->backup->backup];
    }
}
