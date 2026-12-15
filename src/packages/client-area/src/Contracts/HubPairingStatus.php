<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether this panel is paired with PanelAlpha Hub (`/home` `app.hub_paired`).
 * Community pairing only: the paid product answers false, its Hub pairing is
 * the Admin Area's.
 */
interface HubPairingStatus
{
    public function paired(): bool;
}
