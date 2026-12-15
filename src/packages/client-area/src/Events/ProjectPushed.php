<?php

namespace PanelAlpha\ClientArea\Events;

use Illuminate\Foundation\Events\Dispatchable;
use PanelAlpha\ClientArea\Models\Application;

/**
 * A staging push that `WatchPushJob` followed completed: `$source` was
 * pushed onto `$target`. A push may carry the database and with it the
 * site's options, so a paid edition can set the panel's own options on both
 * sites again, as the old panel did. Dispatched synchronously.
 */
final class ProjectPushed
{
    use Dispatchable;

    public function __construct(
        public readonly Application $source,
        public readonly Application $target,
    ) {}
}
