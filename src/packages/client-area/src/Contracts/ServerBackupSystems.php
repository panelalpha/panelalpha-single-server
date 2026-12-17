<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether a project's server makes its backups itself, so the panel keeps no
 * automatic-backup schedule for it (the payload's
 * `server_settings.uses_own_backup_system`, which hides the Automatic
 * Backups switch). An Engine never does: the panel runs its schedule.
 */
interface ServerBackupSystems
{
    public function usesOwnBackupSystem(?int $serverId): bool;
}
