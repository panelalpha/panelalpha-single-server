<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Database\Eloquent\Model;
use PanelAlpha\ApiKeys\Gate\KeyPolicies;
use PanelAlpha\ClientArea\Http\ClientAreaRoutes;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaKeyPolicy;

/**
 * Mounts the user API (every edition calls {@see register()} from its
 * provider's boot: the paid editions and the Community panel): the users'
 * keys at the key gate ({@see ClientAreaKeyPolicy}), so a `rest` key calls
 * the Client Area's own `/api` routes, and the key management routes under
 * the Client Area's `/api` stack. It also marks the user API mounted
 * ({@see mounted()}), so `<panel>/mcp` sends a user MCP key to the
 * {@see McpRouter}.
 */
final class UserApiRegistrar
{
    /** The container binding {@see register()} leaves. */
    public const string MOUNTED = 'client-area.user-api.mounted';

    /**
     * Whether the edition mounted the user API (every edition does; a bare
     * Client Area, as in some tests, does not).
     */
    public static function mounted(): bool
    {
        return app()->bound(self::MOUNTED);
    }

    public static function register(): void
    {
        app()->instance(self::MOUNTED, true);

        /** @var class-string<Model> $users */
        $users = config('auth.providers.users.model');
        app(KeyPolicies::class)->register($users, ClientAreaKeyPolicy::class);

        ClientAreaRoutes::group(static function (): void {
            require __DIR__.'/../../routes/user_api.php';
        });
    }
}
