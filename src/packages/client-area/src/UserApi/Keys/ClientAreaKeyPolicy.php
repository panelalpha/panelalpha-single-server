<?php

namespace PanelAlpha\ClientArea\UserApi\Keys;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PanelAlpha\ApiKeys\Gate\KeyCall;
use PanelAlpha\ApiKeys\Gate\KeyPolicy;
use PanelAlpha\ApiKeys\Operation;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Contracts\UserApiGate;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiActivity;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the panel says about its users' keys at the key gate
 * ({@see \PanelAlpha\ApiKeys\Gate\ApiKeyGate}): a user's `rest` key is the
 * user signed in to the `web` guard, as the browser is, on the Client Area
 * routes offered to keys ({@see ClientAreaApiRoutes}). Beyond what the gate
 * checks on the key itself, a call is refused:
 *
 * - when the key is no user key the panel issued, or the user is gone or no
 *   longer active;
 * - while the REST API is off for the user ({@see UserApiPolicy}), or by the
 *   admin's switch and panel-wide allowlist ({@see UserApiGate});
 * - on a project, or on a service a project is created on, whose plan does
 *   not offer the REST API;
 * - on a project whose service is not active ({@see ServiceStatusGate}), a
 *   read as well as a change.
 *
 * The rate limits are the gate's, for every key ({@see \PanelAlpha\ApiKeys\Gate\ApiKeyGate}).
 *
 * Every call, refused or answered, is in the API log ({@see UserApiActivity}).
 */
final class ClientAreaKeyPolicy implements KeyPolicy
{
    /** The request attribute holding the project the call acts on. */
    private const string PROJECT = 'client-area.api-key.project';

    public function __construct(
        private readonly ClientAreaApiRoutes $routes,
        private readonly UserApiPolicy $policy,
        private readonly UserApiGate $gate,
        private readonly UserApiActivity $activity,
        private readonly EngineResolver $engines,
        private readonly ServiceDirectory $services,
        private readonly ServiceStatusGate $status,
    ) {}

    public function guard(): string
    {
        return 'web';
    }

    public function isMcpDoor(Request $request): bool
    {
        return false;
    }

    public function reaches(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route && $this->routes->offers($route);
    }

    public function projectOf(Request $request, Model $owner): ?string
    {
        $project = $this->project($request, $owner);
        if ($project !== null) {
            return (string) $project->engine_username;
        }
        $route = $request->route();

        return $route instanceof Route && ClientAreaApiRoutes::isProjectPath($route->uri()) ? self::FOREIGN_PROJECT : null;
    }

    public function projectFree(string $operation): bool
    {
        $route = app('router')->getRoutes()->getByName(ClientAreaApiRoutes::PROJECT_LIST_ROUTE);

        return $route instanceof Route && $operation === Operation::of($route, 'GET');
    }

    public function refusal(Request $request, KeyCall $call): ?string
    {
        $token = UserApiToken::query()->find($call->key->getKey());
        $user = $call->owner;
        if (! $token instanceof UserApiToken || $token->kind !== UserApiKind::REST || ! $user instanceof PanelUser || ! $this->policy->active($user)) {
            return 'This key cannot be used.';
        }
        $refusal = $this->gate->refusal(UserApiKind::REST, $request->ip(), null);
        if ($refusal !== null) {
            return $refusal;
        }
        if (! $this->policy->enabled($user, UserApiKind::REST)) {
            return $this->policy->refusal($user, UserApiKind::REST) ?? 'The REST API is not available to you.';
        }
        $project = $this->project($request, $call->owner);
        if ($project !== null && ! $this->policy->enabledForProject($user, $project, UserApiKind::REST)) {
            return 'The API is not available on this project\'s plan.';
        }
        // A project of a service that is not active is out of a key's reach, reads
        // included, as the owner's whole API is once the service is inactive.
        $inactive = $project === null ? null : $this->status->projectRefusal($project);
        if ($inactive !== null) {
            return $inactive;
        }
        // Another user's service is the route's to refuse, as it is the browser's.
        $service = $project === null ? self::serviceOf($request) : null;
        if ($service !== null && $this->services->findForUser($user, $service) !== null && ! $this->policy->enabledForService($user, $service, UserApiKind::REST)) {
            return 'The API is not available on this service\'s plan.';
        }
        return null;
    }

    public function record(Request $request, KeyCall $call, ?Response $response, int $status, ?string $refusal, int $durationMs): void
    {
        $token = UserApiToken::query()->find($call->key->getKey());
        if (! $token instanceof UserApiToken) {
            return;
        }
        $project = $this->project($request, $call->owner);

        $this->activity->recordRest(
            $request,
            $token,
            $this->serverOf($request, $call->owner, $project),
            $project === null ? null : (string) $project->engine_username,
            $call->operation,
            '/'.$request->path(),
            $status,
            $durationMs,
            $refusal,
        );
    }

    /**
     * The server the call acted on: its project's, else that of the user's
     * service it names, else the default server.
     */
    private function serverOf(Request $request, Model $owner, ?Application $project): int
    {
        if ($project !== null) {
            return $project->engine_id;
        }
        $serviceId = self::serviceOf($request);
        $service = $serviceId !== null && $owner instanceof Authenticatable ? $this->services->findForUser($owner, $serviceId) : null;
        if ($service?->serverId !== null) {
            return $service->serverId;
        }

        return $this->engines->defaultEngineId();
    }

    /**
     * The project the call acts on, read once per request.
     */
    private function project(Request $request, Model $owner): ?Application
    {
        if ($request->attributes->has(self::PROJECT)) {
            return self::asProject($request->attributes->get(self::PROJECT));
        }

        $route = $request->route();
        $project = $route instanceof Route && $owner instanceof Authenticatable ? $this->routes->projectOf($route, $owner) : null;
        $request->attributes->set(self::PROJECT, $project);

        return $project;
    }

    /**
     * The service a call without a project names: the route's `{service}`,
     * else the `service_id` a new project is created on (the wizard's deploy
     * and import steps).
     */
    private static function serviceOf(Request $request): ?int
    {
        $route = $request->route();

        return Payload::int($route instanceof Route ? $route->parameter('service') : null) ?? Payload::int($request->input('service_id'));
    }

    private static function asProject(mixed $project): ?Application
    {
        return $project instanceof Application ? $project : null;
    }
}
