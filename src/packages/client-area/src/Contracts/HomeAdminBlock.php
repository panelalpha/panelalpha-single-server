<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The `admin` block of `/home`: present when an admin is signed in to this
 * session ("login as user"), so the CA shows the way back to the Admin Area.
 */
interface HomeAdminBlock
{
    /**
     * `{email, gravatar_hash, app_url, api_url}`, or null without an admin.
     *
     * @return array<string, mixed>|null
     */
    public function forCurrentSession(): ?array;
}
