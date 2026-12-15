<?php

namespace PanelAlpha\ClientArea\Provisioning;

use PanelAlpha\ClientArea\Models\Application;

/**
 * Outcome of ApplicationProvisioner::provision(): the local row (status
 * 'pending' until the Engine task finishes) and the Engine task to follow with
 * GET /tasks/{taskId}.
 *
 * `restoredFrom`: the project was made from a backup another Engine read from
 * a backup store (a restore onto another server); the caller follows the
 * restore with it and tells the user what such a restore does not bring back.
 *
 * `copiedAcross`: the project is the empty one a copy onto another server is
 * made in; the caller starts the copy (`CopyAcrossServersJob`), which backs
 * the source up and fills it.
 */
final readonly class ProvisionResult
{
    public function __construct(
        public Application $application,
        public ?int $taskId,
        public ?BackupSource $restoredFrom = null,
        public bool $copiedAcross = false,
    ) {}
}
