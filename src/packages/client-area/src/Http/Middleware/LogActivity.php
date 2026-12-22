<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PanelAlpha\ClientArea\Activity\ActivityActionMap;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records a panel-side activity entry for every successful mutating Client
 * Area request. The Client Area shows these on the project
 * Logs tab; the Engine keeps no history.
 *
 * `action` is the route name; the CA translates it (or prettifies it). A
 * controller can attach extra data with {@see RequestActivity::attach()}
 * (labels, plugin/theme names, changed values) – it becomes `payload`.
 *
 * Read-only requests are skipped, and a failing log write never fails the
 * request it describes. The user is the one signed in after the request, else
 * the one signed in before it (a sign-out, old `user.logout`).
 *
 * The `activity` middleware alias: the activity log is a Client Area feature,
 * so the controller registers it directly.
 *
 * An admin signed in as the user ("login as user", the paid edition's
 * `ActingAdmin`) is recorded with the entry – `admin_as_user` true and the
 * admin's id – so the user's own logs and last activity leave it out (old
 * `LogRequests`); the user's own entries leave both null.
 */
final class LogActivity
{
    private const MUTATING = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(private readonly RequestActivity $activity) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // The user signed in before the request: a sign-out has none after it.
        $before = $request->user();
        $adminBefore = $this->activity->actingAdmin($request);

        $response = $next($request);

        if (in_array($request->method(), self::MUTATING, true)
            && $response->getStatusCode() >= 200
            && $response->getStatusCode() < 300
        ) {
            $this->record($request, $before, $adminBefore);
        }

        return $response;
    }

    /**
     * @param  array{admin_id: int|null}|null  $adminBefore
     */
    private function record(Request $request, mixed $before, ?array $adminBefore): void
    {
        /** @var mixed $route */
        $route = $request->route();
        $signedIn = $request->user();
        $user = $signedIn ?? ($before instanceof Authenticatable ? $before : null);

        if (! $route instanceof Route || $user === null) {
            return;
        }

        // The CA translates and switches on the **old** action name: a
        // controller override wins (a route registered for two path segments
        // logs under a different old name in each), then a route default, then
        // the map. A route in neither logs nothing – the CA cannot translate a
        // v1 name, so there is no fallback.
        $override = Payload::nullableString($request->attributes->get('activity_action'));
        $routeAction = Payload::nullableString($route->defaults['activity'] ?? null) ?? ActivityActionMap::for($route->getName());
        $action = $override !== null && $override !== '' ? $override : $routeAction;
        if ($action === null) {
            return;
        }

        $application = RequestActivity::projectOf($request);
        $applicationId = $application?->id;
        $payload = is_array($request->attributes->get('activity'))
            ? Payload::object($request->attributes->get('activity'))
            : null;

        // The request deleted its own application row: keep the FK out of it and
        // snapshot what was deleted, so the entry survives. The lookup is
        // id-scoped by design; this line is on ApplicationQueryRule's id-scoped
        // allow-list.
        if ($application !== null
            && $request->method() === 'DELETE'
            && ! Application::query()->whereKey($applicationId)->exists()
        ) {
            $payload = is_array($payload) ? $payload : [];
            $payload[RequestActivity::projectKey($application->id)] = [
                'id' => $application->id,
                'name' => $application->name,
                'domain' => $application->presentedDomain(),
                'type' => $application->type,
            ];
            $applicationId = null;
        }

        $this->activity->record($request, $action, $user->getAuthIdentifier(), $applicationId, $payload, $signedIn === null ? $adminBefore : null);
    }
}
