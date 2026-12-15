<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\GoogleAnalyticsStatus;

/**
 * Community's answer: there is no Google Analytics integration.
 */
final class NoGoogleAnalyticsStatus implements GoogleAnalyticsStatus
{
    public function enabled(): bool
    {
        return false;
    }
}
