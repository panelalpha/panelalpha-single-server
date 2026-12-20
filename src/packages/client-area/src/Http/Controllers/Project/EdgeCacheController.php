<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\EdgeCacheDefensiveModeRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\ToggleStatusRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\EdgeCacheApi;

/**
 * The Edge Cache page of a project on a WP Cloud server, with the old panel's
 * requests and answers. Only WP Cloud has an edge cache: any other server is
 * refused with a 422, as the old panel refused it.
 */
final class EdgeCacheController extends Controller
{
    public function __construct(private readonly ServerTypes $servers) {}

    public function show(Application $application): JsonResponse
    {
        $state = $this->api($application)->state($application->engineProject());

        return response()->json(['isActive' => $state['enabled'], 'isDefensiveMode' => $state['defensive_mode']]);
    }

    /** `{status}`: switched only when it differs from the server's, as in the old panel. */
    public function update(ToggleStatusRequest $request, Application $application): JsonResponse
    {
        $status = self::status($request->validated());
        $api = $this->api($application);
        $project = $application->engineProject();

        if ($api->state($project)['enabled'] !== $status) {
            $api->setEnabled($project, $status);
        }
        $this->log($application, $status);

        return response()->json(['success' => true]);
    }

    public function purge(Application $application): JsonResponse
    {
        $this->api($application)->purge($application->engineProject());
        $this->log($application);

        return response()->json(['success' => true]);
    }

    /**
     * `{status, ttl}`: on for `ttl` seconds from now, or off; switched only
     * when it differs from the server's, as in the old panel.
     */
    public function defensiveMode(EdgeCacheDefensiveModeRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $status = self::status($params);
        $api = $this->api($application);
        $project = $application->engineProject();

        if ($api->state($project)['defensive_mode'] !== $status) {
            $api->setDefensiveMode($project, $status ? self::secondsFromNow(Payload::int($params['ttl'] ?? null) ?? 0) : 0);
        }
        $this->log($application, $status);

        return response()->json(['success' => true]);
    }

    /**
     * The server's edge cache; a project on a server without one is refused.
     *
     * @throws ValidationException
     */
    private function api(Application $application): EdgeCacheApi
    {
        if ($this->servers->ofServer($application->engine_id) !== ServerTypes::WP_CLOUD) {
            throw ValidationException::withMessages(['edge_cache' => [Payload::string(__('client-area::general.edge_cache_wp_cloud_only'))]]);
        }

        return new EdgeCacheApi($application->engine());
    }

    private static function secondsFromNow(int $seconds): int
    {
        return Date::now()->getTimestamp() + $seconds;
    }

    /** @param array<array-key, mixed> $params */
    private static function status(array $params): bool
    {
        return filter_var($params['status'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The old payload (`Helper::loadPayload`): the project and, for a switch,
     * the new status as `Resource`, which the CA's Logs tab shows.
     */
    private function log(Application $application, ?bool $status = null): void
    {
        $payload = [RequestActivity::projectKey($application->id) => [
            'id' => $application->id,
            'name' => $application->name,
            'domain' => $application->domain,
        ]];
        if ($status !== null) {
            $payload['Resource'] = $status;
        }
        RequestActivity::attach($payload);
    }
}
