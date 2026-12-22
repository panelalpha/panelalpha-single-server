<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ProjectActorRoles;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Activity\ActivityLogService;
use PanelAlpha\ClientArea\Http\Presenters\Activity\ActivityLogPresenter;
use PanelAlpha\ClientArea\Http\Requests\Project\ActivityLogListRequest;
use PanelAlpha\ClientArea\Models\ActivityLog;

/**
 * GET /projects/{application}/logs – the panel-side activity
 * history the Client Area shows on the project Logs tab, newest first.
 *
 * The old panel exposed it under `/instances/{id}/logs` too; the CA rewrites
 * that to `/projects` for axios calls, so one route is enough. Query/sort/
 * search live in ActivityLogService, the row shape in ActivityLogPresenter.
 * The sharing entries name every collaborator and invitee with their role, so
 * they are listed only to who may see the shares themselves.
 */
final class ActivityLogController extends Controller
{
    use ResolvesAuthenticatedUser;

    public function __construct(
        private readonly ActivityLogService $logs,
        private readonly ActivityLogPresenter $presenter,
        private readonly AccessResolver $access,
        private readonly ProjectActorRoles $roles,
    ) {}

    public function index(ActivityLogListRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $user = $request->user();
        $seesShares = $user !== null && $this->access->allows($user, $application, 'general.manage_shared_access');

        ['sort_by' => $sortBy, 'sort_dir' => $sortDir, 'logs' => $logs] = $this->logs->paginate($application, [
            'page' => Payload::int($params['page'] ?? null),
            'per_page' => Payload::int($params['per_page'] ?? null),
            'sort_by' => Payload::nullableString($params['sort_by'] ?? null),
            'sort_dir' => Payload::nullableString($params['sort_dir'] ?? null),
            'search_term' => Payload::nullableString($params['search_term'] ?? null),
        ], $seesShares);

        $entries = collect($logs->items());
        $actors = array_values(array_unique(array_filter($entries->map(static fn (ActivityLog $log): int => $log->user_id ?? 0)->all())));
        $roles = $this->roles->rolesOn($application, $this->authenticatedUser($request), $actors);

        return response()->json([
            'data' => $entries
                ->map(fn (ActivityLog $log) => $this->presenter->present($log, $roles))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'sort_by' => $sortBy,
                'sort_dir' => $sortDir,
            ],
        ]);
    }
}
