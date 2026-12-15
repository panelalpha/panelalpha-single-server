<?php

namespace PanelAlpha\ClientArea\Events;

use Illuminate\Foundation\Events\Dispatchable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * A project copy that `WatchCopyJob` followed ended: `$copy` is the mirrored
 * copy when it finished, null when the Engine discarded it (`$error` says
 * why). `$purpose` is what the copy was made for (null: the Client Area's
 * Copy; `WatchCopyJob::PURPOSE_*` otherwise), so the Admin Area can finish a
 * project template or log a clone.
 *
 * Dispatched synchronously.
 */
final class ProjectCopyEnded
{
    use Dispatchable;

    public function __construct(
        public readonly Application $source,
        public readonly string $copyUsername,
        public readonly ?Application $copy,
        public readonly ?string $error,
        public readonly ?string $purpose,
    ) {}
}
