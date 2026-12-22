<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\CrossServerBackups;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\CrossServerRefusal;

/**
 * The controller's {@see CrossServerBackups}: a panel with one Engine, where a
 * backup is always restored on the server that keeps it.
 */
final class NoCrossServerBackups implements CrossServerBackups
{
    public function targetsOf(int $engineId, int $containerId): array
    {
        return [];
    }

    public function readerOn(int $targetEngineId, int $engineId, int $containerId): int
    {
        throw new CrossServerRefusal(CrossServerRefusal::LOCAL_STORE);
    }

    public function storeOf(Application $project): ?int
    {
        return null;
    }

    public function restoring(int $engineId, int $containerId, string $project, int $backupId): bool
    {
        return false;
    }
}
