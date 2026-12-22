<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\CrossServerRefusal;

/**
 * Whether a backup one Engine wrote can be read by another, so a project is
 * restored, or copied, onto another server than its own.
 *
 * An Engine reads another one's backup only from a store both reach, through
 * a container of its own pointing at the writer's location and folder. A
 * backup on a server's own disk is never shared.
 */
interface CrossServerBackups
{
    /**
     * The other Engines on which a backup in container `$containerId` of
     * `$engineId` could be restored. Cheap enough for a listing: no container
     * is made and no store is read, so the restore itself may still be refused.
     *
     * @return list<int>
     */
    public function targetsOf(int $engineId, int $containerId): array;

    /**
     * The Engine container on `$targetEngineId` that reads what the Engine
     * `$engineId` writes into its container `$containerId`, attached when it
     * is not there yet. It is only ever read: never a backup destination.
     *
     * @throws CrossServerRefusal the store is the server's own disk or not the panel's, or the target cannot read it
     */
    public function readerOn(int $targetEngineId, int $engineId, int $containerId): int;

    /**
     * The Engine container on the project's own Engine a backup taken to copy
     * it onto another server goes into: the project's backup destination when
     * that is a remote store other Engines can read; null when its backups go
     * to the server's own disk.
     */
    public function storeOf(Application $project): ?int;

    /**
     * Whether another Engine is making a project from backup `$backupId` of
     * `$project`, which `$engineId` keeps in its container `$containerId` and
     * does not know to be in use.
     */
    public function restoring(int $engineId, int $containerId, string $project, int $backupId): bool;
}
