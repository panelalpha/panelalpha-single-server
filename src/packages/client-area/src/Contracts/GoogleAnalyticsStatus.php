<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether Google Analytics is set up (`/home`
 * `app.integrations.google_analytics_enabled`), which shows the Advanced menu's
 * entry. Not the `report_provider_enabled` flag, which also gates the
 * Statistics tab and the analytics cards.
 */
interface GoogleAnalyticsStatus
{
    public function enabled(): bool;
}
