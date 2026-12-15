<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\EngineAliases;

/**
 * The controller's {@see EngineAliases}: every server is its own Engine.
 */
final class NoEngineAliases implements EngineAliases
{
    public function aliasesOf(int $engineId): array
    {
        return [];
    }
}
