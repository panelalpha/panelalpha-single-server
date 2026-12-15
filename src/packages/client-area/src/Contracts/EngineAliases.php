<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The panel servers that reach the same Engine. An Engine registered under two
 * server rows would get each project mirrored twice, and deleting the ownerless
 * copy deletes the real project, so the sync asks this before a first mirror.
 */
interface EngineAliases
{
    /**
     * The other server ids that reach the Engine of `$engineId`.
     *
     * @return list<int>
     */
    public function aliasesOf(int $engineId): array;
}
