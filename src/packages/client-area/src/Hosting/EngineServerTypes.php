<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Every server is an Engine, which has no end-user control panel to sign in
 * to (old `isSupported('createControlPanelSsoUrl')` was false for it).
 */
final class EngineServerTypes implements ServerTypes
{
    public function ofServer(?int $serverId): string
    {
        return self::ENGINE;
    }

    public function offersControlPanelSso(?int $serverId): bool
    {
        return false;
    }

    public function changesSftpAccessType(?int $serverId): bool
    {
        return false;
    }

    public function newProjectEntries(?int $serverId): array
    {
        return [self::ENGINE_PLACEHOLDER];
    }

    public function controlPanelSsoUrl(Application $application): string
    {
        throw ValidationException::withMessages([__('client-area::general.control_panel_sso_disabled')]);
    }
}
