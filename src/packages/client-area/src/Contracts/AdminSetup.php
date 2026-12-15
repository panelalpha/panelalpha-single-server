<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether a paid panel still waits for its Admin Area setup (no administrator
 * yet), so the guest `/home` points at the Admin Area (`app.setup_url`). The
 * install makes the single-server default client before any administrator, so
 * "no client user yet" is not the signal.
 */
interface AdminSetup
{
    /**
     * True while no administrator exists, false once one does, null when the
     * edition has no Admin Area to ask.
     *
     * @phpstan-impure
     */
    public function required(): ?bool;
}
