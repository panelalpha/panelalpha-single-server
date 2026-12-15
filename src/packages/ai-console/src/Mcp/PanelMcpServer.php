<?php

namespace PanelAlpha\AiConsole\Mcp;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PanelAlpha\ClientArea\UserApi\McpRouter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The panel's own MCP server (`<panel>/mcp`) as the console reaches it: one
 * JSON-RPC message through the {@see McpRouter}, in this process, marked as a
 * call from inside the panel ({@see McpRouter::IN_PANEL}). While it runs the
 * container's `request` is the call, so the routes its tools call see the
 * panel's own host; afterwards it is the worker's again.
 */
class PanelMcpServer
{
    public function __construct(private readonly Application $app) {}

    public function handle(Request $request): Response
    {
        $request->attributes->set(McpRouter::IN_PANEL, true);
        $outer = $this->app->bound('request') ? $this->app->make('request') : null;
        $this->app->instance('request', $request);
        Facade::clearResolvedInstance('request');
        try {
            return $this->app->make(McpRouter::class)->handle($request);
        } finally {
            if ($outer !== null) {
                $this->app->instance('request', $outer);
            }
            Facade::clearResolvedInstance('request');
        }
    }
}
