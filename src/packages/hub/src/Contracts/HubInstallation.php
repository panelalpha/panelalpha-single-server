<?php

namespace PanelAlpha\Hub\Contracts;

/**
 * A panel that also names its own install id (contract §2, §5a, §6,
 * `app_id`): the Hub picks the panel's GO! plan by it from the licence
 * server, so a panel moved from a paid edition to Community still gets the
 * free plan once it connects. Not part of `HubPanel`: a product whose panel
 * does not implement it sends no `app_id`.
 */
interface HubInstallation
{
    /** The panel's UUID v4 install id, or null when it has none. */
    public function appId(): ?string;
}
