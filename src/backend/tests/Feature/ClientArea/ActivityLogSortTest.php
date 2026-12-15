<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectActivityLogListTool;
use Tests\TestCase;

/** The activity log's `sort_by` takes only the columns the list can sort on. */
final class ActivityLogSortTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_an_unknown_sort_column_is_refused_instead_of_echoed_unapplied(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->logRows($user, $application);

        foreach (['id; DROP TABLE tasks--', 'created_at', 'user'] as $column) {
            // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:48
            $this->actingAs($user)
                ->getJson("/api/projects/{$application->id}/logs?sort_by=".rawurlencode($column).'&sort_dir=asc')
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/views/projects/project/advanced/logs/LogsView.vue:534 (the error shows in the content)
                ->assertJsonValidationErrors(['sort_by']);
        }
    }

    public function test_a_known_sort_column_orders_the_rows_and_is_the_one_echoed(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->logRows($user, $application);

        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:48
        $response = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/logs?sort_by=action&sort_dir=asc")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-logs.api.ts:49
            ->assertJsonPath('meta.sort_by', 'action');
        $this->assertSame(['user.instance.a', 'user.instance.b', 'user.instance.c'], array_column((array) $response->json('data'), 'action'));

        // The Client Area's own request: the date, newest first.
        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:48
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/logs?sort_by=date&sort_dir=desc")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-logs.api.ts:49
            ->assertJsonPath('meta.sort_by', 'date');
    }

    public function test_the_mcp_tool_publishes_the_sortable_columns(): void
    {
        /** @var array{inputSchema: array{properties: array<string, array<string, mixed>>}} $definition */
        $definition = ProjectActivityLogListTool::definition();

        $this->assertSame(['date', 'action', 'request_method', 'ip_address'], $definition['inputSchema']['properties']['sort_by']['enum'] ?? null);
    }

    private function logRows(User $user, Application $application): void
    {
        foreach (['user.instance.b', 'user.instance.c', 'user.instance.a'] as $action) {
            ActivityLog::query()->create([
                'application_id' => $application->id,
                'user_id' => $user->id,
                'action' => $action,
                'request_method' => 'POST',
                'request_uri' => "/api/projects/{$application->id}/thing",
                'payload' => [],
            ]);
        }
    }
}
