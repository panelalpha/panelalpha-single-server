<?php

namespace PanelAlpha\ClientArea\Activity;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use PanelAlpha\ApiLogs\ApiActivityQuery;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\ActivityLog;

/**
 * The panel-side activity history of one application (GET
 * /projects/{id}/logs). Filtering and sorting live here.
 */
final class ActivityLogService
{
    /** Sort keys the CA sends → column; the request takes only these. */
    public const array SORTABLE = [
        'date' => 'created_at',
        'action' => 'action',
        'request_method' => 'request_method',
        'ip_address' => 'ip_address',
    ];

    /** Who a project is shared with, and with which role. */
    private const string SHARING_ACTIONS = 'user.instance.shared_access.%';

    /**
     * @param  array{page?: int|null|numeric-string, per_page?: int|null|numeric-string, sort_by?: string|null, sort_dir?: string|null, search_term?: string|null}  $params
     * @param  bool  $withSharing  also the entries that name the people the project is shared with
     * @return array{sort_by: string, sort_dir: string, logs: LengthAwarePaginator<int, ActivityLog>}
     */
    public function paginate(Application $application, array $params, bool $withSharing = false): array
    {
        // The answer's `meta.sort_by` names the order applied, never an
        // unknown key that fell back to the date.
        $sortBy = $params['sort_by'] ?? 'date';
        if (! array_key_exists($sortBy, self::SORTABLE)) {
            $sortBy = 'date';
        }
        $column = self::SORTABLE[$sortBy];
        $sortDir = ($params['sort_dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        // What an admin did while signed in as a user is not the project's
        // history, as in the old panel. Community has no admin.
        $query = ActivityLog::query()->where('application_id', $application->id)->whereNull('admin_as_user');
        if (! $withSharing) {
            $query->whereNotLike('action', self::SHARING_ACTIONS);
        }

        $needle = trim((string) ($params['search_term'] ?? ''));
        if ($needle !== '') {
            // The term's own `%` and `_` match themselves, as in the API
            // activity search.
            $like = ApiActivityQuery::likePattern($needle);
            $escape = "ESCAPE '".ApiActivityQuery::LIKE_ESCAPE."'";
            $query->whereRaw("(action LIKE ? {$escape} OR request_uri LIKE ? {$escape} OR payload LIKE ? {$escape})", [$like, $like, $like]);
        }

        $logs = $query
            // The row's own actor, eager-loaded.
            ->with('user')
            ->orderBy($column, $sortDir)
            ->orderByDesc('id')
            ->paginate((int) ($params['per_page'] ?? 10));

        return ['sort_by' => $sortBy, 'sort_dir' => $sortDir, 'logs' => $logs];
    }
}
