<?php

namespace PanelAlpha\ClientArea\Projects;

/**
 * How an accepted deploy is followed ({@see DeployState::follow()}): the CA
 * notification types its watcher sends when the deploy ends, and the staged
 * archive the watcher deletes afterwards (null for git deploys).
 */
final class DeployWatch
{
    public function __construct(
        public readonly string $finishedType,
        public readonly string $failedType,
        public readonly ?string $archivePath = null,
    ) {}
}
