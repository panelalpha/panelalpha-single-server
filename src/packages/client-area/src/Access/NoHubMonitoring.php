<?php

namespace PanelAlpha\ClientArea\Access;

use DateTimeInterface;
use Illuminate\Support\Collection;
use PanelAlpha\ClientArea\Contracts\HubMonitoring;

/**
 * The default {@see HubMonitoring}: a panel that does not report to the Hub
 * records no monitoring events.
 */
final class NoHubMonitoring implements HubMonitoring
{
    public function recording(): bool
    {
        return false;
    }

    public function applications(): Collection
    {
        return new Collection;
    }

    public function record(string $type, string $appId, string $appName, ?string $reason = null, ?DateTimeInterface $at = null): void {}
}
