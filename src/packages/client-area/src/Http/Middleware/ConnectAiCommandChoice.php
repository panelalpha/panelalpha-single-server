<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Access\Capability;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `connect-ai.commands`: who may read the API access answer
 * (`GET /api/connect-ai/api-access`, the Community owner's also at
 * `/api/community/api-access`) – the Community panel's owner, and on a
 * panel with several users a user whose `/home` lets them choose a Connect AI
 * token's commands (`connect_ai.commands`), because the token dialog reads
 * the commands from it. Anyone else gets 404 before the read.
 */
final class ConnectAiCommandChoice
{
    public function __construct(
        private readonly Container $container,
        private readonly ClientAreaCapabilities $capabilities,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! SingleUserMode::active($this->container)) {
            $user = $request->user();
            // `connect_ai` needs nothing of the `/home` `app` block ({@see Capability::CONNECT_AI}).
            $connectAi = $user instanceof PanelUser
                ? ($this->capabilities->capabilities($user, [])[Capability::CONNECT_AI] ?? false)
                : false;
            abort_unless(is_array($connectAi) && ($connectAi['commands'] ?? false) === true, 404);
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
