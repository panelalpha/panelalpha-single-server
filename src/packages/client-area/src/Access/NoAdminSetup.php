<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Contracts\AdminSetup;

/**
 * The default {@see AdminSetup}: no Admin Area to ask (Community, or a build
 * without the paid Admin Area), so `/home` reads the users table instead.
 */
final class NoAdminSetup implements AdminSetup
{
    /**
     * @phpstan-pure
     */
    public function required(): ?bool
    {
        return null;
    }
}
