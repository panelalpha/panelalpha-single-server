<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\SslOrderStatuses;

/**
 * Community's answer: the panel orders no certificates itself, so no domain has an order.
 */
final class NoSslOrderStatuses implements SslOrderStatuses
{
    public function forDomains(int $applicationId, array $domains): array
    {
        return array_fill_keys($domains, 'none');
    }
}
