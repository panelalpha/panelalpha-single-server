<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\ServiceEmailUsage;
use PanelAlpha\ClientArea\Services\HostingService;

final class NoServiceEmailUsage implements ServiceEmailUsage
{
    public function usage(HostingService $service): ?array
    {
        return null;
    }
}
