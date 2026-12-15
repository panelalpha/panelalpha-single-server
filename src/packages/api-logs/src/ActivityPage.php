<?php

namespace PanelAlpha\ApiLogs;

use Closure;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * One page of the API activity log as the API answers it:
 * `{data, meta: {current_page, last_page, per_page, total}}`.
 */
final class ActivityPage
{
    /**
     * @param  LengthAwarePaginator<int, ApiActivityLog>  $paginator
     * @param  Closure(ApiActivityLog): array<string, mixed>  $present
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    public static function of(LengthAwarePaginator $paginator, Closure $present): array
    {
        return [
            'data' => array_values(array_map($present, $paginator->items())),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
