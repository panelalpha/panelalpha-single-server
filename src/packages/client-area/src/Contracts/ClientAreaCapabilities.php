<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * What the Client Area offers on this panel, to this user (`/home`
 * `app.capabilities`). The Client Area never branches on the edition's name;
 * each difference is a named capability decided here.
 *
 * Every answer carries all {@see \PanelAlpha\ClientArea\Access\Capability}
 * constants, so no reader has to guess what an absent key means.
 */
interface ClientAreaCapabilities
{
    /**
     * The whole map. A guest (`$user` null) gets the panel's answers, with
     * the ones that need a user off.
     *
     * @param  PanelUser|null  $user  the signed-in user, or null for a guest
     * @param  array<string, mixed>  $app  the `/home` `app` block built so far (theme, billing flags)
     * @return array<string, mixed>
     */
    public function capabilities(?PanelUser $user, array $app): array;
}
