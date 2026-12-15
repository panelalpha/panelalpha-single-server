<?php

namespace PanelAlpha\Community\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use PanelAlpha\Community\Backups\BackupStoreManager;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineHealth;

/**
 * Hourly: deletes the backup stores this panel made that are no longer the
 * chosen one, once nothing uses them ({@see BackupStoreManager::discardUnused()}).
 * The Engine refuses the delete while a schedule or a backup uses a store, so
 * a Remove Store or a change made then leaves the store, with its
 * credentials, on the Engine; deleting the projects that used it frees it.
 */
final class DiscardUnusedBackupStores implements ShouldQueue, ChangesOutsideThePanel
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(Container $container, EngineResolver $engines, EngineHealth $health, BackupStoreManager $stores): void
    {
        if (! SingleUserMode::active($container) || $health->isDown($engines->defaultEngineId())) {
            return;
        }

        $stores->discardUnused();
    }
}
