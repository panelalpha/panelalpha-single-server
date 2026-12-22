<?php

namespace PanelAlpha\ClientArea\Listeners;

use PanelAlpha\ClientArea\Contracts\PreCreatedSites;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Jobs\WordPress\WatchWordPressImportJob;
use PanelAlpha\ClientArea\Notifications\ApplicationNotifier;
use PanelAlpha\ClientArea\Projects\PendingProjectDelete;

/**
 * Delivers a requested Client Area notification: the jobs and services fire
 * `ClientAreaNotificationRequested`,
 * and this listener hands it to the notifier, which writes the database row and
 * broadcasts it on the user's channel.
 *
 * The event is dispatched synchronously; the notification itself is queued
 * (`ApplicationNotification` implements `ShouldQueue`).
 *
 * An install failure of a project whose delete is pending
 * ({@see PendingProjectDelete}) is not delivered: neither the bell's row nor
 * the broadcast to the user's other tabs. The delete ended that install.
 * Nobody is told about a site that still waits for its client
 * ({@see PreCreatedSites}).
 */
final class SendApplicationNotification
{
    /** Failures that are no news to the user whose own delete ended the install or import. */
    private const array ENDED_BY_A_DELETE = [InstallWordPressJob::FAILED_TYPE, WatchWordPressImportJob::FAILED_TYPE];

    public function __construct(
        private readonly ApplicationNotifier $notifier,
        private readonly PreCreatedSites $preCreated,
    ) {}

    public function handle(ClientAreaNotificationRequested $event): void
    {
        if (in_array($event->type, self::ENDED_BY_A_DELETE, true) && PendingProjectDelete::pending($event->application->id)) {
            return;
        }
        if ($this->preCreated->isWaiting($event->application)) {
            return;
        }

        $this->notifier->send(
            $event->application,
            $event->type,
            $event->payload(),
            $event->isError,
            $event->includeInstance,
            $event->recipients,
        );
    }
}
