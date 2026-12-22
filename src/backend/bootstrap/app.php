<?php

use App\Support\StorageDirectories;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // The Client Area's `/api/broadcasting/auth` and its channels (the same
    // routes and channels as withBroadcasting()).
    ->booted(function (): void {
        Broadcast::routes(['prefix' => 'api', 'middleware' => ['api', 'auth']]);
        require __DIR__.'/../routes/channels.php';
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // The container nginx is the only reverse proxy in front of php-fpm
        // (server 80 proxies to backend 82), so trust its forwarded headers.
        // X-Forwarded-For makes `$request->ip()` the real client; nginx rewrites
        // it to `$remote_addr` itself. X-Forwarded-Proto is trusted only here
        // (the Engine proxy's TLS termination) and only from loopback - nginx
        // forwards it from a trusted front proxy alone.
        // Behind Cloudflare the client is already resolved before the panel:
        // the Engine's host proxy takes `CF-Connecting-IP` from Cloudflare's
        // own ranges only (its `cloudflare-realip` include) and forwards that
        // address as `X-Forwarded-For`, which the container nginx trusts from
        // TRUSTED_FRONT_PROXIES. The panel reads no Cloudflare header itself.
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );

        // The panel is served over https behind the
        // Engine proxy, so the session cookie must be Secure there. The
        // middleware reads the trusted X-Forwarded-Proto and runs before
        // Sanctum starts the session. Sanctum's `GET /api/csrf-cookie` runs in
        // the `web` group, not `api`, and sets the first guest XSRF-TOKEN and
        // session cookies, so both groups need it.
        $middleware->prependToGroup('api', \App\Http\Middleware\SetSecureSessionCookie::class);
        $middleware->prependToGroup('web', \App\Http\Middleware\SetSecureSessionCookie::class);
        // The saved panel URL's host is stateful for Sanctum; it must run
        // before `statefulApi()` reads `sanctum.stateful`.
        $middleware->prependToGroup('api', \App\Http\Middleware\AddPanelUrlToStatefulDomains::class);

        // Sanctum reads Origin/Referer to decide statefulness but never refuses
        // a foreign one: a write from another site is a 403 here.
        $middleware->appendToGroup('api', \App\Http\Middleware\RefuseForeignOrigin::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\RefuseUnreadableInput::class);

        $middleware->statefulApi();

        // Before the `{application}` binding, which answers 404 for the other user's project.
        $middleware->appendToGroup('api', \App\Http\Middleware\RefuseOtherPageUser::class);
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\RefuseOtherPageUser::class,
        );

        // The Client Area is API-only (no web login screen), so an
        // unauthenticated API request – even a browser navigation like the
        // screenshot <img> – is 401 JSON, never a redirect to a missing route.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');

        // The env-file editor saves the whole file: an empty file (the last
        // variable deleted) must stay "" and a classic .env keeps its trailing
        // newline and edge whitespace. Global middleware runs before routing,
        // so match the path (both `instances` and `projects` segments).
        $isEnvFileSave = static fn (Request $request): bool => $request->isMethod('PUT')
            && preg_match('#^api/server-accounts/\d+/(instances|projects)/\d+/env-file/?$#', $request->path()) === 1;
        // A file or folder name may start or end with a space (`x ` next to
        // `x`), so the file manager's and the user API's `files/*` paths and
        // names stay as sent; an empty one is still null.
        $isFilePathRequest = static fn (Request $request): bool => $request->is('api/file-manager/*', 'api/projects/*/files/*');
        $middleware->trimStrings(except: [$isEnvFileSave, $isFilePathRequest]);
        $middleware->convertEmptyStringsToNull(except: [$isEnvFileSave]);

        $middleware->alias([
            // `password.confirm` that is a no-op unless
            // `auth.require_password_for_2fa` is on.
            'password.confirm.2fa' => \App\Http\Middleware\ConfirmPasswordWhenRequired::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // `/mcp` speaks JSON only: a 405 for a GET or a PUT there is JSON too, whatever the caller accepts.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'mcp', 'mcp/*') || $request->expectsJson(),
        );

        // The `{application}` route binding (and any other findOrFail) must not
        // leak the model FQCN to the Client Area; 1.x answered a generic
        // "Resource not found" 404.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (($request->is('api/*') || $request->expectsJson())
                && $e->getPrevious() instanceof ModelNotFoundException) {
                return response()->json(['message' => 'Not found'], 404);
            }

            // A bare `abort(404)` gets the same "Not found" message, not an
            // empty one the Client Area would show as an empty error box.
            if (($request->is('api/*') || $request->expectsJson()) && trim($e->getMessage()) === '') {
                return response()->json(['message' => 'Not found'], 404, $e->getHeaders());
            }

            return null;
        });

        // A value sealed with the application key cannot be read once that key
        // changed; the answer says so. The error is still logged with its trace,
        // which names the value to set again.
        $exceptions->render(function (DecryptException $e, Request $request) {
            if (! $request->is('api/*', 'mcp', 'mcp/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => 'The panel cannot read a secret it stored: its application key changed since the secret was saved. Set that secret again (the panel\'s log names it), or put the previous application key back.',
                'code' => 'secret_unreadable',
            ], 409);
        });

    })->create();

$storagePath = dirname(dirname(__DIR__)) . '/data/laravel';
$app->useStoragePath($storagePath);

// The entrypoint prepares these, but a checkout run (the test suite,
// `php artisan`) can see a fresh data directory, and Blade needs the views
// cache path to exist. Race-safe: several processes can boot at once.
StorageDirectories::ensure($storagePath, [
    'app/private',
    'app/public',
    'framework/cache/data',
    'framework/sessions',
    'framework/testing',
    'framework/views',
    'logs',
]);

// The config, route and event caches the entrypoint builds at every start.
// They live outside the code tree: the paid images' integrity check refuses any
// unsigned PHP file under backend/, and a restart with a changed environment
// must never read the previous start's values. Without the directory (a
// checkout, the test suite) Laravel reads .env and the routes directly.
$runtimeCache = dirname(dirname(__DIR__)).'/runtime-cache';
if (is_dir($runtimeCache)) {
    foreach (['APP_CONFIG_CACHE' => 'config.php', 'APP_ROUTES_CACHE' => 'routes-v7.php', 'APP_EVENTS_CACHE' => 'events.php'] as $variable => $file) {
        if (getenv($variable) === false) {
            putenv($variable.'='.$runtimeCache.'/'.$file);
            $_ENV[$variable] = $_SERVER[$variable] = $runtimeCache.'/'.$file;
        }
    }
}

return $app;
