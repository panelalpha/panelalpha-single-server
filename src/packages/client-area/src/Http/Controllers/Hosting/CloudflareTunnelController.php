<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Hosting;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Hosting\CloudflareTunnelService;
use PanelAlpha\ClientArea\Http\Requests\Hosting\CloudflareTunnelStoreRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\CloudflareTunnelTokenRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * `/projects/{application}/cloudflare-tunnel`: a project's Cloudflare Tunnel
 * (every edition). The read needs only the project; the writes need
 * `hosting.manage_domains`, as adding a domain does. No route of the old
 * panel: it had no tunnels.
 */
final class CloudflareTunnelController extends Controller
{
    public function __construct(private readonly CloudflareTunnelService $tunnels) {}

    public function show(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->tunnels->state($application)]);
    }

    public function setToken(CloudflareTunnelTokenRequest $request, Application $application): JsonResponse
    {
        $saved = $this->tunnels->setToken($application, Payload::string($request->validated()['token'] ?? null));
        // Never the token itself.
        request()->attributes->set('activity', ['App\\Models\\Application:'.$application->id => ['account_name' => $saved['account_name']]]);

        return response()->json([
            'message' => CloudflareTunnelService::TOKEN_SAVED,
            'data' => ['token' => ['set' => true], 'account_name' => $saved['account_name']],
        ]);
    }

    public function clearToken(Request $request, Application $application): JsonResponse
    {
        $this->tunnels->clearToken($application, $request->boolean('force'));

        return response()->json(['success' => true]);
    }

    public function store(CloudflareTunnelStoreRequest $request, Application $application): JsonResponse
    {
        $validated = $request->validated();
        $tunnel = $this->tunnels->create($application, Payload::string($validated['domain'] ?? null), Payload::string($validated['hostname'] ?? null));
        request()->attributes->set('activity', ['App\\Models\\Application:'.$application->id => ['domain' => $tunnel['domain'], 'hostname' => $tunnel['hostname']]]);

        return response()->json(['data' => $tunnel], 201);
    }

    public function destroy(Request $request, Application $application, string $hostname): JsonResponse
    {
        $this->tunnels->delete($application, $hostname);
        $request->attributes->set('activity', ['App\\Models\\Application:'.$application->id => ['hostname' => strtolower($hostname)]]);

        return response()->json(['success' => true]);
    }
}
