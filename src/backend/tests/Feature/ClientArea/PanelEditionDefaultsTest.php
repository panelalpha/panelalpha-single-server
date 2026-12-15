<?php

namespace Tests\Feature\ClientArea;

use PanelAlpha\ClientArea\Access\DefaultPanelEdition;
use PanelAlpha\ClientArea\Access\EditionMode;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\Hub\Contracts\HubPanel;
use Tests\TestCase;

/**
 * The controller's {@see PanelEdition} and the mode of each name.
 *
 * Contract:
 * - Community (the `community` package in single-user mode) answers
 *   `single-server-community`; without the Community panel and without a paid
 *   binding, the legacy `single`.
 * - The names are the Hub's (`HubPanel`), so the Hub report and both `/home`
 *   payloads speak one vocabulary.
 * - A `multi-server-*` name (one the panel does not know yet included) and the
 *   legacy `multi` are multi-server; Community is its own mode; the rest is
 *   single-server.
 */
final class PanelEditionDefaultsTest extends TestCase
{
    public function test_the_community_panel_is_the_community_edition(): void
    {
        $this->assertInstanceOf(DefaultPanelEdition::class, app(PanelEdition::class));
        $this->assertSame(PanelEdition::COMMUNITY, app(PanelEdition::class)->edition());
        // The Free Hub report names the same edition.
        $this->assertSame(PanelEdition::COMMUNITY, app(HubPanel::class)->product());
    }

    public function test_without_the_community_panel_the_default_is_the_legacy_single_server(): void
    {
        $this->app->instance(CommunityPanel::class, new class implements CommunityPanel
        {
            public function active(): bool
            {
                return false;
            }
        });

        $this->assertSame(PanelEdition::SINGLE_SERVER, app(PanelEdition::class)->edition());
    }

    public function test_the_names_are_the_hubs(): void
    {
        $this->assertSame(HubPanel::COMMUNITY, PanelEdition::COMMUNITY);
        $this->assertSame(HubPanel::PRO, PanelEdition::PRO);
        $this->assertSame(HubPanel::BUSINESS, PanelEdition::BUSINESS);
        $this->assertSame(HubPanel::MULTI_SERVER_BUSINESS, PanelEdition::MULTI_SERVER_BUSINESS);
        $this->assertSame(HubPanel::SINGLE_SERVER, PanelEdition::SINGLE_SERVER);
        $this->assertSame(HubPanel::MULTI_SERVER, PanelEdition::MULTI_SERVER);
    }

    public function test_each_name_has_its_mode(): void
    {
        $modes = [
            PanelEdition::COMMUNITY => EditionMode::COMMUNITY,
            PanelEdition::PRO => EditionMode::SINGLE_SERVER,
            PanelEdition::BUSINESS => EditionMode::SINGLE_SERVER,
            PanelEdition::SINGLE_SERVER => EditionMode::SINGLE_SERVER,
            PanelEdition::MULTI_SERVER_BUSINESS => EditionMode::MULTI_SERVER,
            PanelEdition::MULTI_SERVER => EditionMode::MULTI_SERVER,
            'multi-server-pro' => EditionMode::MULTI_SERVER,
            'multiple' => EditionMode::SINGLE_SERVER,
        ];
        foreach ($modes as $edition => $mode) {
            $this->assertSame($mode, EditionMode::of($edition), $edition);
            $this->assertSame($mode === EditionMode::MULTI_SERVER, EditionMode::isMultiServer($edition), $edition);
            $this->assertSame($mode === EditionMode::COMMUNITY, EditionMode::isCommunity($edition), $edition);
        }

        $this->assertSame(PanelEdition::COMMUNITY, EditionMode::unnamed(EditionMode::COMMUNITY));
        $this->assertSame(PanelEdition::SINGLE_SERVER, EditionMode::unnamed(EditionMode::SINGLE_SERVER));
        $this->assertSame(PanelEdition::MULTI_SERVER, EditionMode::unnamed(EditionMode::MULTI_SERVER));
    }
}
