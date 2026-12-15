<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Http\Presenters\DeployHistoryPresenter;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\DeployEntry;
use PanelAlpha\ClientArea\Projects\DeployHistoryService;

/**
 * Deploy-log history and the live deploy view of container projects, read
 * from the Engine's deploy history: every
 * deploy the Engine keeps, including the ones Connect AI/MCP, `pae` or a deploy
 * hook started. The history is refused 422 for a classic project, as the CA
 * only shows the tab for `type === custom` and the Engine's deploy log is
 * container-only; the live view answers empty instead, because the CA polls it
 * before the project's shape is known.
 */
final class DeployHistoryController extends Controller
{
    public function __construct(
        private readonly DeployHistoryService $deploys,
        private readonly DeployHistoryPresenter $presenter,
    ) {}

    public function index(Application $application): JsonResponse
    {
        $this->assertCustom($application);

        return response()->json([
            'data' => array_map(
                fn (DeployEntry $entry): array => $this->presenter->presentList($application, $entry),
                $this->deploys->history($application),
            ),
        ]);
    }

    public function show(Application $application, string $logId): JsonResponse
    {
        $this->assertCustom($application);

        $deploy = $this->deploys->find($application, $logId);

        return response()->json(['data' => $this->presenter->present($deploy['entry'], $deploy['lines'])]);
    }

    public function download(Application $application, string $logId): JsonResponse
    {
        $this->assertCustom($application);

        $deploy = $this->deploys->find($application, $logId);

        return response()->json($this->presenter->presentDownload($deploy['entry'], $deploy['lines']));
    }

    /**
     * Live view while a deploy runs: the running deploy plus the Engine's current
     * log page. Both are null while nothing runs.
     */
    public function live(Request $request, Application $application): JsonResponse
    {
        // A project is polled before the Engine's mirror carries its shape, so
        // `isContainer()` is false while its first deploy runs: answer the empty
        // view of a quiet project, not a 422.
        if (! $application->isContainer()) {
            return response()->json(['data' => $this->presenter->live(null, null)]);
        }

        $offsetQuery = $request->query('offset');
        $offset = is_numeric($offsetQuery) ? (int) $offsetQuery : 0;

        $live = $this->deploys->live($application, max(0, $offset));

        return response()->json(['data' => $this->presenter->live($live['panel'], $live['engine'])]);
    }

    private function assertCustom(Application $application): void
    {
        // Deploy-log/deploy-cancel are container (DinD) only on the Engine; a
        // classic project is refused up front. A row the Engine has not
        // described yet (created seconds ago, its first deploy running) is not
        // known to be classic: the Engine answers for it.
        if ($application->isMirrored() && ! $application->isContainer()) {
            abort(422, 'Deploy logs are available for container projects only.');
        }
    }
}
