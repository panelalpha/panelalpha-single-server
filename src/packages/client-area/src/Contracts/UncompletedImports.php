<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether the panel still has an import in progress or failed (`/home`
 * `app.single_server.has_uncompleted_imports`), badged in the Admin Area
 * dropdown. Community has no imports.
 */
interface UncompletedImports
{
    public function exists(): bool;
}
