<?php

namespace Tests\Feature\ApiLogs;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ApiLogs\ApiActivityRecorder;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * `panelalpha/api-logs`' writer and table: the strings cut to their columns,
 * a failed write reported and never thrown, and an admin's row (no user).
 */
class ApiActivityRecorderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_row_is_written_with_its_strings_cut_to_their_columns(): void
    {
        $user = User::factory()->create();

        app(ApiActivityRecorder::class)->record([
            'kind' => ApiActivityLog::KIND_MCP,
            'token_type' => ApiActivityLog::TOKEN_MCP,
            'token_id' => 4,
            'token_name' => str_repeat('n', 300),
            'user_id' => $user->id,
            'engine_id' => 1,
            'project' => '',
            'action' => str_repeat('a', 300),
            'status' => 'error',
            'error_message' => str_repeat('e', 600),
            'duration_ms' => -5,
            'ip' => TestNetwork::public(9),
        ]);

        $row = ApiActivityLog::query()->sole();
        $this->assertSame(255, mb_strlen($row->token_name));
        $this->assertNull($row->project);
        $this->assertSame(255, mb_strlen((string) $row->action));
        $this->assertSame(500, mb_strlen((string) $row->error_message));
        $this->assertSame(0, $row->duration_ms);
        $this->assertSame(TestNetwork::public(9), $row->ip);
        $this->assertNull($row->admin_id);
    }

    public function test_a_failed_write_is_reported_and_never_thrown(): void
    {
        Exceptions::fake();

        // No `kind`, `token_type`, `status`…: the insert fails.
        app(ApiActivityRecorder::class)->record(['token_name' => 'broken']);

        Exceptions::assertReported(QueryException::class);
        $this->assertSame(0, ApiActivityLog::query()->count());
    }

    public function test_an_admins_call_has_an_admin_and_no_user(): void
    {
        $this->assertTrue(Schema::hasColumn('api_activity_logs', 'admin_id'));

        app(ApiActivityRecorder::class)->record([
            'kind' => ApiActivityLog::KIND_REST,
            'token_type' => ApiActivityLog::TOKEN_ADMIN,
            'token_id' => 3,
            'token_name' => 'Deploy bot',
            'admin_id' => 7,
            'engine_id' => 0,
            'method' => 'GET',
            'path' => '/api/admin/users',
            'status' => '200',
            'duration_ms' => 12,
        ]);

        $row = ApiActivityLog::query()->sole();
        $this->assertNull($row->user_id);
        $this->assertSame(7, $row->admin_id);
        $this->assertSame(ApiActivityLog::TOKEN_ADMIN, $row->token_type);
    }

    public function test_every_string_is_cut_to_its_column_in_characters(): void
    {
        $user = User::factory()->create();

        app(ApiActivityRecorder::class)->record([
            'kind' => ApiActivityLog::KIND_REST,
            'token_type' => ApiActivityLog::TOKEN_USER,
            'token_id' => 4,
            'token_name' => str_repeat('ż', 300),
            'user_id' => $user->id,
            'engine_id' => 1,
            'project' => str_repeat('p', 256),
            'action' => 'GET /projects',
            'method' => 'PROPFINDXYZ',
            'path' => '/'.str_repeat('a', 3000),
            'status' => '200',
            'duration_ms' => 5,
            'ip' => str_repeat('f', 50),
        ]);

        $row = ApiActivityLog::query()->sole();
        $this->assertSame(str_repeat('ż', 255), $row->token_name);
        $this->assertSame(255, mb_strlen((string) $row->project));
        $this->assertSame('PROPFINDXY', $row->method);
        $this->assertSame(2048, mb_strlen((string) $row->path));
        $this->assertStringStartsWith('/aaa', (string) $row->path);
        $this->assertSame(45, mb_strlen((string) $row->ip));
        $this->assertSame('GET /projects', $row->action);
    }

    public function test_only_the_unknowns_are_null_when_empty(): void
    {
        $user = User::factory()->create();

        app(ApiActivityRecorder::class)->record([
            'kind' => ApiActivityLog::KIND_MCP,
            'token_type' => ApiActivityLog::TOKEN_MCP,
            'token_id' => 4,
            'token_name' => '',
            'user_id' => $user->id,
            'engine_id' => 1,
            'project' => '',
            'action' => '',
            'method' => '',
            'path' => '',
            'status' => 'error',
            'error_message' => '',
            'duration_ms' => 0,
            'ip' => '',
        ]);

        $row = ApiActivityLog::query()->sole();
        $this->assertSame([null, null, null], [$row->project, $row->action, $row->error_message]);
        // A token's name, the method, the path and the address stay as given.
        $this->assertSame(['', '', '', ''], [$row->token_name, $row->method, $row->path, $row->ip]);
        $this->assertSame(0, $row->duration_ms);
    }

    public function test_a_duration_is_kept_unless_negative_and_a_value_that_is_no_string_is_left_alone(): void
    {
        $user = User::factory()->create();
        $recorder = app(ApiActivityRecorder::class);
        $row = static fn (array $columns): array => [
            'kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_REST, 'token_id' => 1, 'token_name' => 'CI',
            'user_id' => $user->id, 'engine_id' => 1, 'method' => 'GET', 'path' => '/projects', 'status' => '200', 'duration_ms' => 5, ...$columns,
        ];

        $recorder->record($row(['duration_ms' => 1234, 'token_name' => 'kept']));
        $recorder->record($row(['duration_ms' => PHP_INT_MIN, 'token_name' => 'floor']));
        $recorder->record($row(['project' => null, 'action' => null, 'ip' => null, 'token_name' => 'nulls']));

        $this->assertSame(['kept' => 1234, 'floor' => 0, 'nulls' => 5], ApiActivityLog::query()->orderBy('id')->pluck('duration_ms', 'token_name')->all());
        $nulls = ApiActivityLog::query()->where('token_name', 'nulls')->sole();
        $this->assertSame([null, null, null], [$nulls->project, $nulls->action, $nulls->ip]);
    }

    public function test_a_write_the_database_refuses_is_reported_and_the_next_one_still_written(): void
    {
        Exceptions::fake();
        $user = User::factory()->create();
        $recorder = app(ApiActivityRecorder::class);
        $row = [
            'kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_REST, 'token_id' => 1, 'token_name' => 'CI',
            'user_id' => $user->id, 'engine_id' => 1, 'method' => 'GET', 'path' => '/projects', 'status' => '200', 'duration_ms' => 5,
        ];

        // A user that does not exist: the foreign key refuses the row.
        $recorder->record(['user_id' => $user->id + 100] + $row);
        // An exception of the write itself, not only of the database.
        ApiActivityLog::creating(static function (ApiActivityLog $entry): void {
            if ($entry->token_name === 'boom') {
                throw new \RuntimeException('The log is full.');
            }
        });
        $recorder->record(['token_name' => 'boom'] + $row);
        $recorder->record($row);

        Exceptions::assertReported(QueryException::class);
        Exceptions::assertReported(static fn (\RuntimeException $e): bool => $e->getMessage() === 'The log is full.');
        $this->assertSame(['CI'], ApiActivityLog::query()->pluck('token_name')->all());
    }

    /**
     * Making `user_id` nullable keeps its foreign key: a deleted user's rows
     * go with the user.
     */
    public function test_a_users_rows_still_go_with_the_user(): void
    {
        $user = User::factory()->create();
        app(ApiActivityRecorder::class)->record([
            'kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_USER, 'token_id' => 1, 'token_name' => 'CI',
            'user_id' => $user->id, 'engine_id' => 1, 'method' => 'GET', 'path' => '/projects', 'status' => '200', 'duration_ms' => 5,
        ]);
        $this->assertSame(1, ApiActivityLog::query()->count());

        $user->delete();

        $this->assertSame(0, ApiActivityLog::query()->count());
    }
}
