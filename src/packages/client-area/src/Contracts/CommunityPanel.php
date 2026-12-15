<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether this panel is the Community panel (`/home` `app.community_panel`):
 * its Client Area has the Community pages (Tasks, Settings, the setup Hub step)
 * and no Admin Area link. The default answers false; the Community package
 * binds its own.
 */
interface CommunityPanel
{
    public function active(): bool;
}
