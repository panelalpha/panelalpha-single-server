<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The host's copy of the default Engine's `system/info`, which `/home` and
 * the create wizard read instead of the Engine. Code that changes what the
 * Engine reports there, such as the sites base domain, has it read again, so
 * they agree with the change at once.
 */
interface EngineSystemInfoCache
{
    public function refreshNow(): void;
}
