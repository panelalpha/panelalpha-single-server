<?php

namespace PanelAlpha\ClientArea\UserApi;

use PanelAlpha\ClientArea\Contracts\UserApiGate;

/**
 * Community's answer: no admin switch and no allowlist stands before a key.
 */
final class OpenUserApiGate implements UserApiGate
{
    public function refusal(string $kind, ?string $ip, mixed $keyIps): ?string
    {
        return null;
    }
}
