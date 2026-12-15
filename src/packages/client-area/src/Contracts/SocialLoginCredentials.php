<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Social-login credentials kept by the panel, preferred by the host over the
 * environment. Without such a source the host reads `config/services.php`.
 */
interface SocialLoginCredentials
{
    /**
     * The OAuth client of an enabled provider (the CA's slug: `google`,
     * `facebook`, `github`, `linkedin`), or null when this source has none.
     *
     * @return array{client_id: string, client_secret: string}|null
     */
    public function for(string $provider): ?array;
}
