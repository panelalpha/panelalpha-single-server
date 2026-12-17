<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\ServiceReadGate;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Http\Controllers\Project\ProjectController;
use PanelAlpha\ClientArea\Http\Controllers\Project\ScreenshotController;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\PendingProjectDelete;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * On every Client Area route (mounted by {@see \PanelAlpha\ClientArea\Http\ClientAreaRoutes}),
 * so for the browser, a REST key and an MCP tool alike: a non-GET request
 * answers 403 with the old message (old `ServiceStatusCheck`) when it acts on
 * a project whose service is not active, or on such a service's own hosting.
 *
 * - The project is every route parameter that names one by its panel id
 *   ({@see ClientAreaApiRoutes::PROJECT_PARAMETERS}: `{application}`, already
 *   resolved for the user, and the hosting routes' `{instanceId}` and
 *   `{accountId}`, such as the container actions).
 * - The service is a route's `{service}` (containers, proxy rules, DNS
 *   records, e-mail), except the routes in {@see OPEN}.
 *
 * A read of a project whose service is suspended or cancelled answers 403 the
 * same way ({@see ServiceReadGate}), for the session as for a REST key or MCP
 * token. The reads in {@see READS_OPEN} stay, and so does every read that
 * names no project (the project list, the services), so a suspended user still
 * sees the projects. A parameter that names nothing of the user's is left to
 * the route, which answers it.
 *
 * A write to a project whose delete is under way ({@see PendingProjectDelete})
 * answers the 409 a second delete gets ({@see ProjectController::DELETE_RUNNING}),
 * before the service check. The delete of a project whose install failed is
 * not refused: it serves nothing, and a failed staging copy would otherwise
 * stay until the service is active again.
 */
final class RefuseInactiveServiceWrites
{
    private const array READS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Service routes a service that is not active still takes, by name: it
     * can be cancelled, and the onboarding domain step creates a project,
     * which answers its own 422 for such a service.
     *
     * @var array<string, string> route name => reason
     */
    public const array OPEN = [
        'user.service.cancel' => 'A service that is not active can still be cancelled.',
        'client-area.hosting.services.domains.store' => 'It creates a project, refused with its own 422.',
    ];

    /**
     * Reads of a project a suspended or cancelled service still answers, by
     * controller action: the project page loads the project to learn its
     * service's status and goes back to the list with "Your service is
     * suspended", and the list shows each project's thumbnail.
     *
     * @var array<string, string> action => reason
     */
    public const array READS_OPEN = [
        ProjectController::class.'@show' => 'The project page reads the service status from it before it goes back to the list.',
        ScreenshotController::class.'@show' => 'The thumbnail of the project list.',
        ScreenshotController::class.'@jpg' => 'The thumbnail of the project list.',
    ];

    /**
     * Service reads that open a session on the service, refused as a change
     * is, by route name: the mailboxes of a suspended service stay listed, as
     * they were, but its webmail does not sign in.
     *
     * @var array<string, string> route name => reason
     */
    public const array SIGN_INS = [
        'user.hosting.email_account.get_webmail_sso_url' => 'A webmail sign-in uses the mail service.',
    ];

    public function __construct(
        private readonly ServiceStatusGate $gate,
        private readonly ApplicationRepository $applications,
        private readonly ServiceReadGate $reads,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return $next($request);
        }
        if (in_array($request->getMethod(), self::READS, true)) {
            $refusal = array_key_exists((string) $route->getName(), self::SIGN_INS)
                ? $this->refusal($route, $request->user())
                : $this->readRefusal($route, $request->user());
            if ($refusal !== null) {
                abort(403, $refusal);
            }

            return $next($request);
        }

        $refusal = $this->refusal($route, $request->user());
        if ($refusal !== null) {
            abort(403, $refusal);
        }

        return $next($request);
    }

    private function refusal(Route $route, ?Authenticatable $user): ?string
    {
        foreach (ClientAreaApiRoutes::PROJECT_PARAMETERS as $parameter) {
            $project = $route->hasParameter($parameter) ? $this->project($route->parameter($parameter), $user) : null;
            if ($project !== null && $route->getActionName() !== ProjectController::class.'@destroy' && PendingProjectDelete::pending($project->id)) {
                // The project's delete runs (or waits for the Engine): a change now is lost with it, and
                // the Engine's half-removed project answers unrelated errors.
                abort(409, sprintf(ProjectController::DELETE_RUNNING, (string) $project->engine_username));
            }
            if ($project !== null && self::removesFailedProject($route, $project)) {
                continue;
            }
            $refusal = $project === null ? null : $this->gate->projectRefusal($project);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        $service = $route->hasParameter('service') ? Payload::int($route->parameter('service')) : null;
        if ($service === null || $user === null || array_key_exists((string) $route->getName(), self::OPEN)) {
            return null;
        }

        return $this->gate->serviceRefusal($user, $service);
    }

    /**
     * The delete of a project whose install failed (a failed staging copy, a
     * site the server never made): it serves nothing and holds nothing of the
     * service, so its owner may remove it while the service is not active.
     */
    private static function removesFailedProject(Route $route, Application $project): bool
    {
        return $route->getActionName() === ProjectController::class.'@destroy' && $project->status === 'failed';
    }

    /**
     * The refusal of a read of a project whose service is suspended or
     * cancelled, or null.
     */
    private function readRefusal(Route $route, ?Authenticatable $user): ?string
    {
        if (array_key_exists($route->getActionName(), self::READS_OPEN)) {
            return null;
        }
        foreach (ClientAreaApiRoutes::PROJECT_PARAMETERS as $parameter) {
            $project = $route->hasParameter($parameter) ? $this->project($route->parameter($parameter), $user) : null;
            $refusal = $project === null ? null : $this->reads->projectReadRefusal($project);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * The user's project a parameter names, or null.
     */
    private function project(mixed $value, ?Authenticatable $user): ?Application
    {
        if ($value instanceof Application) {
            return $value;
        }
        $id = Payload::int($value);
        if ($id === null || $user === null) {
            return null;
        }

        try {
            return $this->applications->findForUser($user, $id);
        } catch (ModelNotFoundException|HttpExceptionInterface) {
            return null;
        }
    }
}
