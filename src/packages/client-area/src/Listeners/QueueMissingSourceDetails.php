<?php

namespace PanelAlpha\ClientArea\Listeners;

use PanelAlpha\ClientArea\Events\EngineProjectsSynced;
use PanelAlpha\ClientArea\Sync\SourceFactsWarmer;

final class QueueMissingSourceDetails
{
    public function __construct(private readonly SourceFactsWarmer $warmer) {}

    public function handle(EngineProjectsSynced $event): void
    {
        $this->warmer->queueMissing($event->engineId);
    }
}
