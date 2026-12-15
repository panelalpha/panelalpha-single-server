<?php

namespace App\Support;

use PanelAlpha\ClientArea\Contracts\GoCatalogAccess;
use PanelAlpha\Hub\Go\GoToken;

/**
 * `/home` `app.go_catalog` in every edition: the panel can ask PanelAlpha Hub
 * for a Go token, paired with the Hub or with a licence key (the paid
 * editions'). The Hub package is in every build and each edition binds where
 * its pairing and licence key live; nothing here calls the Hub or Go.
 */
final class HubGoCatalogAccess implements GoCatalogAccess
{
    public function __construct(private readonly GoToken $token) {}

    public function available(): bool
    {
        return $this->token->canRequest();
    }
}
