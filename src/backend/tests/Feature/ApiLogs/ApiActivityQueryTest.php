<?php

namespace Tests\Feature\ApiLogs;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ApiLogs\ApiActivityQuery;
use Tests\TestCase;

/**
 * The admin listing's filters over the whole API activity log: every user's
 * and admin's rows, each filter alone, the status split of MCP and REST rows,
 * the inclusive date range, the search words, and an unknown value matching
 * nothing.
 */
class ApiActivityQueryTest extends TestCase
{
    use RefreshDatabase;

    private int $userId;

    private int $otherUserId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->userId = User::factory()->create()->id;
        $this->otherUserId = User::factory()->create()->id;

        $this->row('mcp-ok', ['kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_MCP, 'user_id' => $this->userId, 'action' => 'project_list', 'status' => 'success'], '2026-11-01 08:00:00');
        $this->row('mcp-failed', ['kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_OAUTH, 'user_id' => $this->userId, 'project' => 'shop', 'action' => 'project_delete', 'status' => 'error'], '2026-11-02 23:59:59');
        $this->row('rest-ok', ['kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_USER, 'user_id' => $this->otherUserId, 'method' => 'GET', 'path' => '/projects/shop/domains', 'status' => '200'], '2026-11-03 00:00:00');
        $this->row('rest-redirect', ['kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_REST, 'user_id' => $this->otherUserId, 'method' => 'GET', 'path' => '/projects', 'status' => '302'], '2026-11-04 10:00:00');
        $this->row('rest-refused', ['kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_USER, 'user_id' => $this->userId, 'method' => 'DELETE', 'path' => '/projects/blog', 'status' => '403'], '2026-11-05 10:00:00');
        $this->row('admin-failed', ['kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_ADMIN, 'admin_id' => 7, 'method' => 'POST', 'path' => '/api/admin/users', 'status' => '500'], '2026-11-06 10:00:00');
        $this->row('admin-mcp', ['kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_ADMIN, 'admin_id' => 8, 'action' => 'list_users', 'status' => 'success'], '2026-11-07 10:00:00');
    }

    public function test_without_filters_every_row_comes_newest_first(): void
    {
        $this->assertSame(
            ['admin-mcp', 'admin-failed', 'rest-refused', 'rest-redirect', 'rest-ok', 'mcp-failed', 'mcp-ok'],
            $this->names([]),
        );
    }

    public function test_each_filter_narrows_the_rows(): void
    {
        $this->assertSame(['admin-mcp', 'mcp-failed', 'mcp-ok'], $this->names(['kind' => 'mcp']));
        $this->assertSame(['admin-mcp', 'admin-failed'], $this->names(['actor' => 'admin']));
        $this->assertSame(['rest-refused', 'rest-redirect', 'rest-ok', 'mcp-failed', 'mcp-ok'], $this->names(['actor' => 'user']));
        $this->assertSame(['rest-redirect', 'rest-ok'], $this->names(['user_id' => $this->otherUserId]));
        $this->assertSame(['admin-failed'], $this->names(['admin_id' => '7']));
        $this->assertSame(['rest-refused', 'rest-ok'], $this->names(['token_type' => ApiActivityLog::TOKEN_USER]));
        $this->assertSame(['admin-mcp', 'mcp-ok'], $this->names(['kind' => 'mcp', 'status' => 'success']));
    }

    public function test_an_error_is_a_failed_mcp_call_or_a_rest_status_of_400_or_more(): void
    {
        $this->assertSame(['admin-failed', 'rest-refused', 'mcp-failed'], $this->names(['status' => ApiActivityQuery::STATUS_ERROR]));
        $this->assertSame(['admin-mcp', 'rest-redirect', 'rest-ok', 'mcp-ok'], $this->names(['status' => ApiActivityQuery::STATUS_SUCCESS]));
    }

    public function test_the_date_range_includes_both_days(): void
    {
        $this->assertSame(['rest-ok', 'mcp-failed'], $this->names(['date_from' => '2026-11-02', 'date_to' => '2026-11-03']));
        $this->assertSame(['admin-mcp'], $this->names(['date_from' => '2026-11-07']));
        $this->assertSame(['mcp-ok'], $this->names(['date_to' => '2026-11-01']));
    }

    public function test_every_search_word_matches_the_path_action_project_or_token_name(): void
    {
        $this->assertSame(['rest-ok', 'mcp-failed'], $this->names(['search_term' => 'shop']));
        $this->assertSame(['mcp-failed'], $this->names(['search_term' => ' shop  delete ']));
        $this->assertSame(['admin-failed'], $this->names(['search_term' => 'admin/users']));
        $this->assertSame(['admin-mcp'], $this->names(['search_term' => 'token-admin-mcp']));
        $this->assertSame([], $this->names(['search_term' => 'shop users']));
    }

    public function test_an_unknown_value_matches_no_row_and_an_empty_one_no_filter(): void
    {
        foreach (['kind' => 'soap', 'actor' => 'robot', 'user_id' => 'abc', 'token_type' => 'session', 'status' => 'pending', 'date_from' => '2026-13-01', 'date_to' => 'yesterday'] as $key => $value) {
            $this->assertSame([], $this->names([$key => $value]), $key);
        }

        $this->assertCount(7, $this->names(['kind' => '', 'actor' => null, 'search_term' => '  ', 'status' => []]));
    }

    public function test_the_caller_may_sort_and_search_itself(): void
    {
        $query = ApiActivityQuery::filtered(['kind' => 'rest'], newestFirst: false);
        $this->assertSame([], $query->getQuery()->orders ?? []);

        $query->where(static fn ($words) => ApiActivityQuery::search($words, 'projects'))->orderBy('id');

        $this->assertSame(['rest-ok', 'rest-redirect', 'rest-refused'], $query->pluck('token_name')->map(static fn (string $name): string => substr($name, 6))->all());
    }

    public function test_the_ids_are_whole_numbers_given_as_digits_or_integers(): void
    {
        $this->assertSame(['admin-failed'], $this->names(['admin_id' => 7]));
        $this->assertSame(['admin-failed'], $this->names(['admin_id' => ' 7 ']));
        $this->assertSame(['rest-redirect', 'rest-ok'], $this->names(['user_id' => (string) $this->otherUserId]));

        foreach (['-7', '7.0', '7a', '0x7', '1e1'] as $id) {
            $this->assertSame([], $this->names(['admin_id' => $id]), $id);
            $this->assertSame([], $this->names(['user_id' => $id]), $id);
        }
        $this->assertSame([], $this->names(['admin_id' => -7]));
        // A value that is no string or integer is no filter.
        foreach ([7.0, true, ['7'], null] as $ignored) {
            $this->assertCount(7, $this->names(['admin_id' => $ignored]), json_encode($ignored) ?: '');
        }
    }

    public function test_the_filters_combine(): void
    {
        $this->assertSame(['rest-refused', 'mcp-failed'], $this->names(['actor' => 'user', 'status' => 'error']));
        $this->assertSame(['rest-refused'], $this->names(['user_id' => $this->userId, 'kind' => 'rest']));
        $this->assertSame([], $this->names(['actor' => 'admin', 'user_id' => $this->userId]));
        $this->assertSame(['admin-failed'], $this->names(['token_type' => ApiActivityLog::TOKEN_ADMIN, 'kind' => 'rest', 'date_from' => '2026-11-06', 'date_to' => '2026-11-06']));
        // An unknown value anywhere matches nothing, whatever the rest.
        $this->assertSame([], $this->names(['kind' => 'mcp', 'actor' => 'robot']));
    }

    public function test_the_status_boundaries_of_rest_and_mcp(): void
    {
        $this->row('rest-399', ['kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_REST, 'user_id' => $this->userId, 'status' => '399'], '2026-10-01 00:00:00');
        $this->row('rest-400', ['kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_REST, 'user_id' => $this->userId, 'status' => '400'], '2026-10-01 00:00:01');
        $this->row('rest-599', ['kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_REST, 'user_id' => $this->userId, 'status' => '599'], '2026-10-01 00:00:02');
        $this->row('rest-100', ['kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_REST, 'user_id' => $this->userId, 'status' => '100'], '2026-10-01 00:00:03');
        // An MCP row's status is its word: neither another word nor a number is an error.
        $this->row('mcp-500', ['kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_MCP, 'user_id' => $this->userId, 'status' => '500'], '2026-10-01 00:00:04');

        $window = ['date_to' => '2026-10-31'];
        $this->assertSame(['rest-599', 'rest-400'], $this->names(['status' => 'error'] + $window));
        $this->assertSame(['rest-100', 'rest-399'], $this->names(['status' => 'success'] + $window));
        $this->assertSame(['mcp-500', 'rest-100', 'rest-599', 'rest-400', 'rest-399'], $this->names($window));
        $this->assertSame([], $this->names(['status' => 'ERROR'] + $window));
        $this->assertSame(['rest-599', 'rest-400'], $this->names(['status' => ' error '] + $window));
    }

    public function test_the_date_edges(): void
    {
        // The last second of a day is in it, the next day's first second is not.
        $this->assertSame(['mcp-failed'], $this->names(['date_from' => '2026-11-02', 'date_to' => '2026-11-02']));
        $this->assertSame(['rest-ok'], $this->names(['date_from' => '2026-11-03', 'date_to' => '2026-11-03']));
        // A range that ends before it starts, and a day with nothing.
        $this->assertSame([], $this->names(['date_from' => '2026-11-05', 'date_to' => '2026-11-04']));
        $this->assertSame([], $this->names(['date_from' => '2026-12-01']));

        foreach (['2026-02-30', '2026-11-1', '26-11-01', '2026-11-01 00:00:00', '2026/11/01', '01.11.2026', '2026-00-10'] as $date) {
            $this->assertSame([], $this->names(['date_from' => $date]), $date);
            $this->assertSame([], $this->names(['date_to' => $date]), $date);
        }
        // A leap day is a day.
        $this->assertSame([], $this->names(['date_from' => '2028-02-29']));
        $this->assertCount(7, $this->names(['date_to' => '2028-02-29']));
    }

    public function test_a_search_word_is_matched_in_the_path_action_project_or_token_name_only(): void
    {
        // The path, the action, the project and the token name; no other column.
        $this->assertSame(['rest-refused'], $this->names(['search_term' => '/projects/blog']));
        $this->assertSame(['mcp-ok'], $this->names(['search_term' => 'project_list']));
        $this->assertSame(['mcp-failed'], $this->names(['search_term' => 'project_delete']));
        $this->assertSame(['rest-redirect'], $this->names(['search_term' => 'token-rest-redirect']));
        $this->assertSame([], $this->names(['search_term' => 'POST']), 'the method is not searched');
        $this->assertSame([], $this->names(['search_term' => '403']), 'nor the status');
        // Every word, in any order, each in any column.
        $this->assertSame(['mcp-failed'], $this->names(['search_term' => "delete\tshop"]));
        $this->assertSame(['rest-ok'], $this->names(['search_term' => "shop\ndomains"]));
    }

    public function test_a_search_words_wildcards_and_escapes_are_matched_as_typed(): void
    {
        $this->row('percent', ['kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_USER, 'user_id' => $this->userId, 'path' => '/files/100%25', 'status' => '200'], '2026-11-08 10:00:00');
        $this->row('literal', ['kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_MCP, 'user_id' => $this->userId, 'action' => 'wp_option\get', 'status' => 'success'], '2026-11-08 10:00:01');
        $this->row('bang', ['kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_MCP, 'user_id' => $this->userId, 'project' => 'shop!', 'status' => 'success'], '2026-11-08 10:00:02');

        // `%` and `_` are no wildcards: neither matches every row.
        $this->assertSame(['percent'], $this->names(['search_term' => '%']));
        $this->assertSame(['percent'], $this->names(['search_term' => '0%2']));
        $this->assertSame(['literal', 'admin-mcp', 'mcp-failed', 'mcp-ok'], $this->names(['search_term' => '_']));
        $this->assertSame([], $this->names(['search_term' => 'project_lis_']), 'an underscore matches only itself');
        $this->assertSame(['mcp-ok'], $this->names(['search_term' => 't_l']));
        // A backslash and the escape character are themselves.
        $this->assertSame(['literal'], $this->names(['search_term' => 'option\get']));
        $this->assertSame([], $this->names(['search_term' => 'option\\\\get']));
        $this->assertSame(['bang'], $this->names(['search_term' => 'shop!']));
        $this->assertSame([], $this->names(['search_term' => '!%']));
        $this->assertSame('%a!%b!_c!!d\e%', ApiActivityQuery::likePattern('a%b_c!d\e'));
    }

    public function test_rows_of_the_same_second_come_newest_id_first(): void
    {
        $this->row('same-1', ['kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_MCP, 'user_id' => $this->userId, 'status' => 'success'], '2026-11-08 10:00:00');
        $this->row('same-2', ['kind' => ApiActivityLog::KIND_MCP, 'token_type' => ApiActivityLog::TOKEN_MCP, 'user_id' => $this->userId, 'status' => 'success'], '2026-11-08 10:00:00');

        $this->assertSame(['same-2', 'same-1', 'admin-mcp'], array_slice($this->names([]), 0, 3));
        $this->assertSame(['created_at', 'id'], array_column(ApiActivityQuery::filtered([])->getQuery()->orders ?? [], 'column'));
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function row(string $name, array $columns, string $at): void
    {
        $row = ApiActivityLog::query()->create([
            'token_id' => 1,
            'token_name' => 'token-'.$name,
            'engine_id' => 1,
            'duration_ms' => 5,
            ...$columns,
        ]);
        $row->forceFill(['created_at' => $at])->save();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function names(array $filters): array
    {
        return array_values(ApiActivityQuery::filtered($filters)->pluck('token_name')
            ->map(static fn (string $name): string => substr($name, 6))
            ->all());
    }
}
