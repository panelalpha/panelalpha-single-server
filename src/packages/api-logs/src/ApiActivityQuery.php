<?php

namespace PanelAlpha\ApiLogs;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The whole API activity log filtered as an admin listing asks for it, every
 * user's and admin's calls. The filters are the listing's validated query;
 * a missing, null or empty one does not filter, an unknown value matches no
 * row:
 *
 *  - `kind`: {@see ApiActivityLog::KIND_REST} or {@see ApiActivityLog::KIND_MCP};
 *  - `actor`: {@see self::ACTOR_USER} (a row with a user) or {@see self::ACTOR_ADMIN} (a row with an admin);
 *  - `user_id`, `admin_id`: one user's or admin's rows;
 *  - `token_type`: one of the `ApiActivityLog::TOKEN_*` values;
 *  - `status`: {@see self::STATUS_ERROR} – an MCP `error`, or a REST HTTP
 *    status of 400 or more – or {@see self::STATUS_SUCCESS}, the rest;
 *  - `date_from`, `date_to`: `YYYY-MM-DD`, both days included, in the app's
 *    timezone;
 *  - `search_term`: every word matches one of {@see self::SEARCHED_COLUMNS}
 *    (as {@see search()} does).
 *
 * Plain SQL comparisons only, so SQLite, MySQL and PostgreSQL answer alike: a
 * search word is matched as typed, its `%`, `_` and `\` no wildcards or
 * escapes ({@see likePattern()}).
 */
final class ApiActivityQuery
{
    public const string ACTOR_USER = 'user';

    public const string ACTOR_ADMIN = 'admin';

    public const string STATUS_SUCCESS = 'success';

    public const string STATUS_ERROR = 'error';

    /** What `search_term` matches. */
    public const array SEARCHED_COLUMNS = ['path', 'action', 'project', 'token_name'];

    /**
     * The LIKE escape character the search names: SQLite has none by
     * default, and a backslash would need escaping again in a MySQL string
     * literal.
     */
    public const string LIKE_ESCAPE = '!';

    /**
     * The matching rows, newest first; `$newestFirst` false leaves the order
     * to a caller that sorts by a requested column (an order set here would
     * come before it).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<ApiActivityLog>
     */
    public static function filtered(array $filters, bool $newestFirst = true): Builder
    {
        $query = ApiActivityLog::query();

        $kind = self::value($filters, 'kind');
        if ($kind !== null) {
            self::matchOneOf($query, 'kind', $kind, [ApiActivityLog::KIND_REST, ApiActivityLog::KIND_MCP]);
        }

        $actor = self::value($filters, 'actor');
        if ($actor !== null) {
            $actors = [self::ACTOR_USER => 'user_id', self::ACTOR_ADMIN => 'admin_id'];
            if (isset($actors[$actor])) {
                $query->whereNotNull($actors[$actor]);
            } else {
                self::nothing($query);
            }
        }

        foreach (['user_id', 'admin_id'] as $column) {
            $id = self::value($filters, $column);
            if ($id === null) {
                continue;
            }
            if (ctype_digit($id)) {
                $query->where($column, (int) $id);
            } else {
                self::nothing($query);
            }
        }

        $tokenType = self::value($filters, 'token_type');
        if ($tokenType !== null) {
            self::matchOneOf($query, 'token_type', $tokenType, [
                ApiActivityLog::TOKEN_MCP,
                ApiActivityLog::TOKEN_OAUTH,
                ApiActivityLog::TOKEN_REST,
                ApiActivityLog::TOKEN_USER,
                ApiActivityLog::TOKEN_ADMIN,
            ]);
        }

        $status = self::value($filters, 'status');
        if ($status === self::STATUS_ERROR) {
            self::outcome($query, 'error', '>=');
        } elseif ($status === self::STATUS_SUCCESS) {
            self::outcome($query, 'success', '<');
        } elseif ($status !== null) {
            self::nothing($query);
        }

        self::dates($query, self::value($filters, 'date_from'), self::value($filters, 'date_to'));

        $words = preg_split('/\s+/', self::value($filters, 'search_term') ?? '', -1, PREG_SPLIT_NO_EMPTY);
        foreach ($words === false ? [] : $words as $term) {
            $query->where(static fn (Builder $words) => self::search($words, $term));
        }

        if ($newestFirst) {
            $query->orderByDesc('created_at')->orderByDesc('id');
        }

        return $query;
    }

    /**
     * One search word against {@see self::SEARCHED_COLUMNS}, OR-ed into the
     * query: the shape of a listing's own search callback, for a caller that
     * splits `search_term` itself (then it leaves `search_term` out of the
     * filters).
     *
     * @param  Builder<ApiActivityLog>  $query
     */
    public static function search(Builder $query, string $term): void
    {
        foreach (self::SEARCHED_COLUMNS as $column) {
            // Plain lower-case names that need no quoting in any of the three.
            $query->orWhereRaw($column." like ? escape '".self::LIKE_ESCAPE."'", [self::likePattern($term)]);
        }
    }

    /**
     * A LIKE pattern that holds the word anywhere, the word's own `%` and `_`
     * (and the escape character) escaped with {@see self::LIKE_ESCAPE}. A
     * backslash is no escape under an explicit `ESCAPE`, so it stays itself.
     */
    public static function likePattern(string $term): string
    {
        $escape = self::LIKE_ESCAPE;

        return '%'.str_replace([$escape, '%', '_'], [$escape.$escape, $escape.'%', $escape.'_'], $term).'%';
    }

    /**
     * MCP calls with the given status, or REST calls whose HTTP status
     * compares to 400 as given: an error is an MCP `error` or a REST 4xx or
     * 5xx. REST stores the status as its three digits, so a string comparison
     * orders them as numbers.
     *
     * @param  Builder<ApiActivityLog>  $query
     * @param  '>='|'<'  $restOperator
     */
    private static function outcome(Builder $query, string $mcpStatus, string $restOperator): void
    {
        $query->where(static function (Builder $where) use ($mcpStatus, $restOperator): void {
            $where->where(static fn (Builder $mcp) => $mcp->where('kind', ApiActivityLog::KIND_MCP)->where('status', $mcpStatus))
                ->orWhere(static fn (Builder $rest) => $rest->where('kind', ApiActivityLog::KIND_REST)->where('status', $restOperator, '400'));
        });
    }

    /**
     * @param  Builder<ApiActivityLog>  $query
     */
    private static function dates(Builder $query, ?string $from, ?string $to): void
    {
        foreach (['>=' => $from, '<' => $to] as $operator => $date) {
            if ($date === null) {
                continue;
            }
            $day = self::day($date);
            if ($day === null) {
                self::nothing($query);
            } else {
                // `date_to` is the day's end: before the next day starts.
                $query->where('created_at', $operator, $operator === '<' ? $day->addDay() : $day);
            }
        }
    }

    private static function day(string $date): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        $day = Carbon::createFromFormat('!Y-m-d', $date);

        return $day instanceof Carbon && $day->format('Y-m-d') === $date ? $day : null;
    }

    /**
     * @param  Builder<ApiActivityLog>  $query
     * @param  list<string>  $allowed
     */
    private static function matchOneOf(Builder $query, string $column, string $value, array $allowed): void
    {
        if (in_array($value, $allowed, true)) {
            $query->where($column, $value);
        } else {
            self::nothing($query);
        }
    }

    /**
     * @param  Builder<ApiActivityLog>  $query
     */
    private static function nothing(Builder $query): void
    {
        $query->whereRaw('1 = 0');
    }

    /**
     * A filter as a trimmed string, or null when it is missing or empty.
     *
     * @param  array<string, mixed>  $filters
     */
    private static function value(array $filters, string $key): ?string
    {
        $value = $filters[$key] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
