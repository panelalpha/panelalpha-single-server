<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\ServerTextForClients;

/**
 * Every server is an Engine: its texts reach the Client Area as they are,
 * after the Client Area's own redaction ({@see EngineText}).
 */
final class VerbatimServerText implements ServerTextForClients
{
    public function forClient(string $text): string
    {
        return $text;
    }
}
