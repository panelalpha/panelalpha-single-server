<?php

namespace PanelAlpha\Community\Hub;

use DateTimeInterface;
use Illuminate\Support\Collection;
use PanelAlpha\ClientArea\Contracts\HubMonitoring;
use PanelAlpha\Hub\HubEvents;
use PanelAlpha\Hub\HubPairing;

/**
 * The Community panel's Hub monitoring events (hub-connect-contract.md §6a):
 * recorded in the Hub package's outbox while the panel is paired, for the
 * apps the report lists.
 */
final class CommunityHubMonitoring implements HubMonitoring
{
    public function __construct(
        private readonly HubPairing $pairing,
        private readonly HubEvents $events,
        private readonly CommunityHubPanel $panel,
    ) {}

    public function recording(): bool
    {
        return $this->pairing->isPaired();
    }

    public function applications(): Collection
    {
        return $this->panel->mirrored();
    }

    public function record(string $type, string $appId, string $appName, ?string $reason = null, ?DateTimeInterface $at = null): void
    {
        $this->events->record($type, $appId, $appName, $reason, $at);
    }
}
