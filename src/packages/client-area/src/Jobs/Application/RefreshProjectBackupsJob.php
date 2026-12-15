<?php

namespace PanelAlpha\ClientArea\Jobs\Application;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;

final class RefreshProjectBackupsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * The sync worker's last queue (`sync,refresh`), never the `default`
     * worker's: a burst of page refreshes never holds up a quick job a user
     * waits for, such as a plan's limits.
     */
    public const QUEUE = 'refresh';

    public int $tries = 1;

    public int $timeout = 90;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $applicationId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return 'client-area:project-backups:'.$this->applicationId;
    }

    public function handle(BackupService $backups): void
    {
        $application = Application::query()->find($this->applicationId);
        if ($application === null) {
            return;
        }

        try {
            $backups->refreshDetails($application);
        } catch (EngineUnavailableException|ConnectionException) {
            // The server does not answer. Nothing is lost: the page keeps the cached facts and the next read
            // queues another refresh, so the job does not fail.
        } catch (EngineRequestException $e) {
            // The Engine no longer has the project: a create cancelled from its
            // progress (the Engine removes the project) or a delete that has not
            // reached the panel's row yet. Nothing to refresh, and no failed job.
            if ($e->engineStatus === 404) {
                return;
            }

            throw $e;
        }
    }
}
