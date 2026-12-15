<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use PanelAlpha\ClientArea\Support\DemoMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Http\Concerns\RequiresWordPressProject;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Jobs\WordPress\WordPressMcpJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\WordPressMcp;

/**
 * The Client Area's WordPress MCP page (old `User\Instance\Wordpress\McpController`):
 * the connector's state, and its enable and disable, queued as the old jobs
 * were. The writes need `wordpress.manage_mcp` (routes); the page is a
 * WordPress page, so another project type gets the WordPress endpoints' 422.
 */
final class WordPressMcpController extends Controller
{
    use RequiresWordPressProject;

    /** The plan does not offer WordPress MCP (the Client Area hides the page then). */
    public const string NOT_ON_PLAN = 'WordPress MCP is not available on this plan.';

    public function __construct(
        private readonly WordPressMcp $mcp,
        private readonly ServiceDirectory $services,
    ) {
        $this->requireWordPressProject();
    }

    public function show(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->mcp->status($application)]);
    }

    /**
     * Old `store()`. A plan without `wordpress_mcp_enabled` answers 403, so the
     * switch cannot be bypassed through the API.
     */
    public function store(Application $application): JsonResponse
    {
        // A demo panel queues no change on the site ({@see DemoMode}).
        DemoMode::refuse();
        abort_unless($this->services->ofApplication($application)->wordpressMcpEnabled, 403, self::NOT_ON_PLAN);

        WordPressMcpJob::dispatch($application->id, WordPressMcpJob::ENABLE);

        return response()->json(['success' => true]);
    }

    /**
     * Old `destroy()`: taking the connector off stays possible after the
     * plan's switch went off.
     */
    public function destroy(Application $application): JsonResponse
    {
        DemoMode::refuse();
        WordPressMcpJob::dispatch($application->id, WordPressMcpJob::DISABLE);

        return response()->json(['success' => true]);
    }
}
