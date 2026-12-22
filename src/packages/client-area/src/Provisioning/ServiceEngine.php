<?php

namespace PanelAlpha\ClientArea\Provisioning;

use PanelAlpha\ClientArea\Contracts\NewProjectEngine;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\EngineClient\Contracts\EngineResolver;

/**
 * Without plans nothing moves a service: its own Engine, else the only one.
 */
final class ServiceEngine implements NewProjectEngine
{
    public function __construct(private readonly EngineResolver $engines) {}

    public function engineIdFor(HostingService $service): int
    {
        return $service->serverId ?? $this->engines->defaultEngineId();
    }
}
