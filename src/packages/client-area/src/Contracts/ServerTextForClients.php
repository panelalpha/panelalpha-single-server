<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * How a hosting server's own failure text reads in the Client Area. A server
 * the panel reaches through an edition (a control panel) words its refusals
 * for that server's administrator: its internal error ids, the login the
 * panel uses on it. The Client Area shows such a text through
 * {@see \PanelAlpha\ClientArea\Support\EngineText::forClient()}; the Admin
 * Area, the notifications to admins and the logs keep the server's own text.
 *
 * The default changes nothing: the Engine's texts already pass the Client
 * Area's own redaction ({@see \PanelAlpha\ClientArea\Support\EngineText}).
 */
interface ServerTextForClients
{
    /**
     * The text as a client reads it; the same text when nothing in it is
     * the server's own. Applying it twice changes nothing more.
     */
    public function forClient(string $text): string;
}
