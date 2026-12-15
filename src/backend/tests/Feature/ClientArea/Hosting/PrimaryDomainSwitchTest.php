<?php

namespace Tests\Feature\ClientArea\Hosting;

use PanelAlpha\ClientArea\Contracts\PrimaryDomainSwitcher;
use PanelAlpha\ClientArea\Hosting\EnginePrimaryDomainSwitch;
use Tests\TestCase;

/**
 * The Engine's one-call switch is the `PrimaryDomainSwitcher` default. The
 * flow itself is DomainsTest's `test_set_as_primary_*`.
 */
final class PrimaryDomainSwitchTest extends TestCase
{
    public function test_the_controller_binds_the_engine_switch(): void
    {
        $this->assertInstanceOf(EnginePrimaryDomainSwitch::class, app(PrimaryDomainSwitcher::class));
        $this->assertFalse(class_exists('PanelAlpha\\ClientArea\\Hosting\\ComposedPrimaryDomainSwitch'));
    }
}
