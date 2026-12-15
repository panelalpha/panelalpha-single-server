<?php

namespace PanelAlpha\ClientArea\Access;

use Illuminate\Contracts\Container\Container;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\PanelEdition;

/**
 * The default {@see PanelEdition}: Community when the Community panel is
 * active, otherwise the legacy `single`. The paid `admin-area-controller`
 * replaces this binding with the licence's answer ({@see BootedEdition}).
 * Asked at call time, as `/home` asks it.
 */
final class DefaultPanelEdition implements PanelEdition
{
    public function __construct(private readonly Container $container) {}

    public function edition(): string
    {
        try {
            $community = $this->container->make(CommunityPanel::class)->active();
        } catch (SingleUserModeException) {
            // Some single-user answers replaced and some not (only a test
            // double does that): not the Community panel. The project payload
            // asks on every request, so this must not fail it.
            $community = false;
        }

        return $community ? self::COMMUNITY : self::SINGLE_SERVER;
    }
}
