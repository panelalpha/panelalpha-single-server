<?php

namespace PanelAlpha\ClientArea\Events;

use Illuminate\Foundation\Events\Dispatchable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * A new WordPress site is ready: a clean install or a project template copy
 * finished on the project the onboarding created, a copy of a WordPress
 * project was mirrored, or a WordPress project's staging was created. A paid
 * edition applies its plan to the new site here, as the old panel did after
 * an install or staging. A WordPress import is not one (the old import
 * applied nothing of the plan).
 *
 * Dispatched synchronously, before the site's `installation_finished` (or
 * `create_staging_finished`) notification. A listener that still sets the
 * site up after this run holds that notification ($finishedNotification) and
 * sends it, or the failure, once the site is ready.
 */
final class WordPressSiteCreated
{
    use Dispatchable;

    /** A clean WordPress install. */
    public const string INSTALL = 'install';

    /** A copy of a project template filled the new project. */
    public const string TEMPLATE = 'template';

    /** A copy of another WordPress project (the Client Area's Copy, an Admin Area clone or template). */
    public const string COPY = 'copy';

    /** A staging of a WordPress project. */
    public const string STAGING = 'staging';

    private bool $finishedNotificationHeld = false;

    /**
     * @param  self::INSTALL|self::TEMPLATE|self::COPY|self::STAGING  $origin
     * @param  string|null  $finishedNotification  the Client Area notification the job sends next (its type), when it sends one
     */
    public function __construct(
        public readonly Application $application,
        public readonly string $origin,
        public readonly ?string $finishedNotification = null,
    ) {}

    /**
     * Leave the job's finished notification to the listener; false when the
     * job sends none (nothing is held then).
     */
    public function holdFinishedNotification(): bool
    {
        if ($this->finishedNotification === null) {
            return false;
        }
        $this->finishedNotificationHeld = true;

        return true;
    }

    public function finishedNotificationHeld(): bool
    {
        return $this->finishedNotificationHeld;
    }
}
