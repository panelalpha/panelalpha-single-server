<?php

namespace PanelAlpha\ClientArea\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\BackupKey\BackupKeyRefusal;
use PanelAlpha\ClientArea\BackupKey\BackupKeys;
use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;

/**
 * Gives the Engines the panel's backup key outside a request
 * ({@see BackupKeys::sync()}): queued when an Engine is added or its
 * connection changes, so a new server holds the key before its first backup
 * rather than at the next scheduled check. It carries no key: the key is read
 * from the vault when the job runs. A demo panel runs none.
 */
final class SyncBackupKeyJob implements ChangesOutsideThePanel, ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 60;

    public function handle(BackupKeys $keys): void
    {
        try {
            $keys->sync();
        } catch (BackupKeyRefusal) {
            // Another change to the keys is running; it brings the Engines in step itself.
        }
    }
}
