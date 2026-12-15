<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Support\DemoMode;

/**
 * The Community panel's capabilities ({@see Capability::community()}), the
 * controller's default. A demo panel offers no upgrade, no Hub pairing and no
 * setup wizard: a visitor must not pair the shared demo with their Hub
 * account or set it up again. My Plans follows the billing flag of `/home`
 * (never on in Community).
 */
final class CommunityCapabilities implements ClientAreaCapabilities
{
    public function capabilities(?PanelUser $user, array $app): array
    {
        $demo = DemoMode::on();

        return [
            ...Capability::community(),
            Capability::SETUP_WIZARD => ! $demo,
            Capability::UPGRADE => ! $demo,
            Capability::HUB_PAIRING => ! $demo,
            Capability::SERVICES_PAGE => ($app['billing_enabled'] ?? false) === true,
        ];
    }
}
