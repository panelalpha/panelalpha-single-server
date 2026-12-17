<?php

namespace PanelAlpha\ClientArea\Hosting;

use PanelAlpha\ClientArea\Contracts\ServerBackupSystems;

/**
 * Every server is an Engine, whose automatic backups the panel schedules.
 */
final class EngineBackupSystems implements ServerBackupSystems
{
    public function usesOwnBackupSystem(?int $serverId): bool
    {
        return false;
    }
}
