<?php

namespace PanelAlpha\ClientArea\Contracts;

use PanelAlpha\ClientArea\Models\Application;

/**
 * Where a project's backups go (the Engine backup container) and how many
 * automatic backups the schedule keeps. The default is the first container the
 * Engine lists; the paid Admin Area binds its container rules (old
 * `Application::matchBackupContainer()`).
 */
interface BackupDestination
{
    /**
     * The Engine container for the project's backups – its id (or name) as the
     * Engine's `container` field takes it – or null when the Engine has none.
     */
    public function containerFor(Application $application): ?string;

    /**
     * The number of scheduled backups the Engine keeps (its `keep_last`,
     * 1–365), or null for the Engine's default.
     */
    public function keepLastFor(Application $application): ?int;
}
