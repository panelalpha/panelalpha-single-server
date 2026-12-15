<?php

namespace PanelAlpha\ClientArea\Contracts;

use DateTimeInterface;
use Illuminate\Support\Collection;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Where the Client Area's monitoring events for PanelAlpha Hub go
 * (hub-connect-contract.md §6a): app changes after each Engine sync and
 * install and backup outcomes. The default records nothing.
 *
 * The event types repeat the Hub's `PanelAlpha\Hub\HubEvents` because the
 * controller does not depend on the Hub package.
 */
interface HubMonitoring
{
    public const string APP_DOWN = 'app_down';

    public const string APP_UP = 'app_up';

    public const string APP_INSTALL_STARTED = 'app_install_started';

    public const string APP_INSTALL_SUCCEEDED = 'app_install_succeeded';

    public const string APP_INSTALL_FAILED = 'app_install_failed';

    public const string APP_REMOVED = 'app_removed';

    public const string BACKUP_SUCCEEDED = 'backup_succeeded';

    public const string BACKUP_FAILED = 'backup_failed';

    /**
     * Whether the panel records monitoring events now: paired with the Hub,
     * in an edition that reports to it.
     */
    public function recording(): bool;

    /**
     * The applications the Hub lists in the report (`apps`), in the report's
     * order: the ones whose state changes are events.
     *
     * @return Collection<int, Application>
     */
    public function applications(): Collection;

    /**
     * Records one event for the Hub; never throws.
     *
     * @param  string|null  $reason  shown to the customer: one plain sentence the panel wrote, never an Engine message
     */
    public function record(string $type, string $appId, string $appName, ?string $reason = null, ?DateTimeInterface $at = null): void;
}
