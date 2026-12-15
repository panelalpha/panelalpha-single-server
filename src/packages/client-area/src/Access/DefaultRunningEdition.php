<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Contracts\RunningEdition;

/**
 * The default {@see RunningEdition}: a panel without a licence of its own runs
 * the edition it is ({@see PanelEdition}), asked at call time.
 */
final class DefaultRunningEdition implements RunningEdition
{
    public function __construct(private readonly PanelEdition $edition) {}

    public function running(): string
    {
        return $this->edition->edition();
    }
}
