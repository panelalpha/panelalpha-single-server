<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether the Client Area offers PanelAlpha Go's catalog (`/home`
 * `app.go_catalog`): the panel is paired with the Hub or has a licence key, so
 * it can ask the Hub for a Go token. Reads settings only, never the Hub or Go.
 */
interface GoCatalogAccess
{
    public function available(): bool;
}
