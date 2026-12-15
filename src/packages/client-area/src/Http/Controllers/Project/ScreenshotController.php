<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectScreenshotJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ScreenshotService;
use PanelAlpha\ClientArea\Projects\ThumbnailRefreshStatus;

/**
 * Website screenshot for a project: queue its refresh and report how it
 * went, serve the base64 payload and serve the JPG the Client Area embeds in
 * project cards.
 *
 * The CA builds `screenshot.jpg` by hand, so an `/instances/...` alias exists;
 * it appends `?time=<screenshot_time>` as a cache-buster.
 */
final class ScreenshotController extends Controller
{
    public function __construct(private readonly ScreenshotService $screenshots) {}

    /**
     * GET /projects/{application}/screenshot – base64 of the stored image.
     */
    public function show(Application $application): JsonResponse
    {
        $jpg = $this->screenshots->jpg($application);

        return response()->json(['base64' => $jpg === null ? null : base64_encode($jpg)]);
    }

    /**
     * GET /projects/{application}/screenshot.jpg – the stored JPG, or a 1×1 GIF
     * placeholder so the CA never shows a broken image (old screenshotJpg).
     */
    public function jpg(Request $request, Application $application): Response
    {
        return $this->screenshots->jpgResponse($application, $request, 'private, max-age=604800');
    }

    /**
     * POST /projects/{application}/refresh-thumbnail – queue a fresh screenshot
     * and answer 202 at once: a Lighthouse run can take longer than a browser
     * waits. The Client Area polls {@see refreshStatus()}.
     */
    public function refresh(Application $application): JsonResponse
    {
        ThumbnailRefreshStatus::pending($application->id);
        RefreshProjectScreenshotJob::dispatch($application->id, thumbnailOnly: true);

        return response()->json(ThumbnailRefreshStatus::of($application), 202);
    }

    /**
     * GET /projects/{application}/refresh-thumbnail – where the queued refresh
     * stands: `{status: pending|done|failed, screenshot_time, message?}`.
     */
    public function refreshStatus(Application $application): JsonResponse
    {
        return response()->json(ThumbnailRefreshStatus::of($application));
    }
}
