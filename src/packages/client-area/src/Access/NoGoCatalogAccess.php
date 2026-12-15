<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Contracts\GoCatalogAccess;

/**
 * The default {@see GoCatalogAccess}: no PanelAlpha Go catalog.
 */
final class NoGoCatalogAccess implements GoCatalogAccess
{
    public function available(): bool
    {
        return false;
    }
}
