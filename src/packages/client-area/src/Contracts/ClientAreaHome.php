<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The Client Area's `/home` payload for a signed-in user, which every request
 * that signs the user in answers (`/login`, the paid `/register` and
 * `/verify-code`). The host binds it.
 */
interface ClientAreaHome
{
    /**
     * @return array<string, mixed>
     */
    public function payloadFor(Authenticatable $user): array;
}
