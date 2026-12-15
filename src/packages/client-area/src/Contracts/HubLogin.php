<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether the login page offers "Sign in with PanelAlpha" (`/home`
 * `app.hub_login`, `Login.vue:547-548`). Only a paired single-user Community
 * panel offers it in the Client Area; the paid Hub login is the Admin Area's.
 */
interface HubLogin
{
    public function available(): bool;
}
