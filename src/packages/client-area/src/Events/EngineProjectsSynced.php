<?php

namespace PanelAlpha\ClientArea\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * One Engine's project list finished a real sync: `SyncEnginesJob` fires it
 * after every `syncIfStale()` that read the Engine, and `SyncMcpScopes`
 * listens (Connect AI scopes). Dispatched synchronously; it carries only the
 * Engine id.
 */
final class EngineProjectsSynced
{
    use Dispatchable;

    public function __construct(public readonly int $engineId) {}
}
