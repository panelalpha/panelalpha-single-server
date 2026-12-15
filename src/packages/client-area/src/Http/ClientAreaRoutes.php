<?php

namespace PanelAlpha\ClientArea\Http;

use Closure;
use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Middleware\ForgetAppHealthAfterWrites;
use PanelAlpha\ClientArea\Http\Middleware\RefuseInactiveServiceWrites;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The shared mount point of the Client Area route files: the controller and
 * the edition packages mount theirs through it, so every route is under `/api`
 * with exactly the configured middleware stack, followed by `user-action`
 * ({@see \PanelAlpha\ClientArea\Http\Middleware\RefusePendingUserAction}: a
 * user who must change their password or set up the forced 2FA does that
 * first), then {@see RefuseInactiveServiceWrites} (no change to a project
 * whose service is not active), then {@see ForgetAppHealthAfterWrites}.
 */
final class ClientAreaRoutes
{
    /**
     * @param  Closure(): void  $routes
     */
    public static function group(Closure $routes): void
    {
        Route::prefix('api')
            ->middleware(self::middleware())
            ->group(static function () use ($routes): void {
                // After the configured stack, so the user is signed in and
                // `{application}` is resolved: a held user hears why first, and
                // only a user who may go on has the service looked up.
                Route::middleware(['user-action', RefuseInactiveServiceWrites::class, ForgetAppHealthAfterWrites::class])->group($routes);
            });
    }

    /**
     * The `api` route middleware stack. An app may override the config list with
     * a single string or null (no extra middleware); both pass through unchanged.
     * A list keeps only its string entries; any other value becomes null.
     *
     * @return array<array-key, string>|string|null
     */
    public static function middleware(): array|string|null
    {
        /** @var mixed $configured the host app may override the package default */
        $configured = config('client-area.route_middleware', ['api', 'auth']);

        if ($configured === null || is_string($configured)) {
            return $configured;
        }

        return is_array($configured) ? Payload::strings($configured) : null;
    }
}
