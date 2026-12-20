<?php

namespace PanelAlpha\ClientArea\Events;

use Illuminate\Foundation\Events\Dispatchable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * A project's main domain changed and the Engine rename was committed;
 * `SearchReplaceOnDomainChange` runs the WordPress search-replace. The
 * Engine's rename deletes the old main domain's tunnels itself.
 *
 * `oldDomainKept`: a primary domain switch, after which the old main domain
 * is still one of the project's domains (an addon), not a rename.
 *
 * Dispatched synchronously; it carries the model and the old/new domains.
 */
final class ProjectDomainChanged
{
    use Dispatchable;

    public function __construct(
        public readonly Application $application,
        public readonly ?string $oldDomain,
        public readonly string $newDomain,
        public readonly bool $oldDomainKept = false,
    ) {}
}
