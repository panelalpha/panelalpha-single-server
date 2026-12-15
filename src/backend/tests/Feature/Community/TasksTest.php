<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Tasks view's list (`/api/community/tasks`): the Community owner's whole
 * Engine list, and on a panel with several users the tasks of the user's own
 * projects only, in the same shape.
 */
class TasksTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private function signedIn(): static
    {
        $this->configureEngine();

        return $this->actingAs(User::factory()->create());
    }

    private function project(int $id, string $username, ?string $name): Application
    {
        return Application::query()->create([
            'engine_id' => EngineConnection::DEFAULT_ID,
            'engine_project_id' => $id,
            'engine_username' => $username,
            'name' => $name,
            'domain' => $username.'.example.com',
            'status' => 'active',
            'type' => 'wordpress',
        ]);
    }

    /**
     * One item of the Engine's task list (`TaskSummaryResource`).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function engineTask(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'job_id' => null,
            'queue' => 'default',
            'job_type' => 'App\\Jobs\\DeployProject',
            'status' => 'completed',
            'details' => ['action' => 'deploy'],
            'username' => 'u10',
            'pid' => null,
            'pid_start_time' => null,
            'queued_at' => '2026-10-15T10:00:00.000000Z',
            'started_at' => '2026-10-15T10:00:05.000000Z',
            'completed_at' => '2026-10-15T10:01:00.000000Z',
            'failed_at' => null,
            'cancelled_at' => null,
            'action' => 'deploy',
            'created_by_token_id' => 1,
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     * @param  array<string, int>  $meta
     */
    private function fakeEngine(array $tasks, array $meta = []): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
            'engine.example.com/api/tasks*' => Http::response([
                'data' => $tasks,
                'links' => [],
                'meta' => array_merge(['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => count($tasks)], $meta),
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function engineQuery(): array
    {
        $query = [];
        Http::assertSent(function (Request $request) use (&$query): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), '/api/tasks');
        });

        return $query;
    }

    public function test_rows_are_linked_to_projects_by_engine_username(): void
    {
        $this->project(10, 'u10', 'Shop');
        $this->project(11, 'u11', null);
        $this->fakeEngine([
            $this->engineTask(3, ['username' => 'u10']),
            $this->engineTask(2, ['username' => 'u11']),
            $this->engineTask(1, ['username' => 'ghost']),
            $this->engineTask(0, ['username' => null, 'job_type' => 'App\\Jobs\\DeleteBackupContainer', 'action' => 'delete_container']),
        ], ['last_page' => 4, 'total' => 190]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $response = $this->signedIn()->getJson('/api/community/tasks')->assertOk();

        $response
            // CA reads: src/frontend/client-area/src/views/account/tasks/TaskProjectCell.vue:53 (project, username), TaskProjectCell.vue:15 (id), :17 (name), :19 (domain)
            ->assertJsonPath('data.0.project', ['id' => Application::query()->where('engine_username', 'u10')->value('id'), 'name' => 'Shop', 'domain' => 'u10.example.com'])
            ->assertJsonPath('data.0.username', 'u10')
            // The name falls back to the Engine username.
            ->assertJsonPath('data.1.project.name', 'u11')
            ->assertJsonPath('data.1.project.domain', 'u11.example.com')
            // CA reads: src/frontend/client-area/src/views/account/tasks/TaskProjectCell.vue:53 (an unknown or null username has no project)
            ->assertJsonPath('data.2.project', null)
            ->assertJsonPath('data.2.username', 'ghost')
            ->assertJsonPath('data.3.project', null)
            ->assertJsonPath('data.3.username', null)
            // CA reads: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:62 (data), :276 (meta.total), :277 (meta.last_page)
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 4, 'per_page' => 50, 'total' => 190]);

        $this->assertSame(
            ['id', 'action', 'push_direction', 'job_type', 'status', 'username', 'project', 'error', 'queued_at', 'started_at', 'finished_at'],
            array_keys($response->json('data.0')),
        );
        // CA reads: src/frontend/client-area/src/views/account/tasks/tasks-table.ts:160 (action), :76 (job_type)
        $this->assertSame('deploy', $response->json('data.0.action'));
        $this->assertSame('App\\Jobs\\DeleteBackupContainer', $response->json('data.3.job_type'));
    }

    public function test_a_staging_copy_without_a_name_shows_the_staging_name_of_its_parent(): void
    {
        $parent = $this->project(10, 'twp1', 'twp1');
        $this->project(11, 'twp18669', null)->forceFill(['staging_of_id' => $parent->id])->save();
        $this->project(12, 'plain', null);
        $this->fakeEngine([
            $this->engineTask(3, ['username' => 'twp18669']),
            $this->engineTask(2, ['username' => 'twp1']),
            $this->engineTask(1, ['username' => 'plain']),
        ]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->signedIn()->getJson('/api/community/tasks')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/TaskProjectCell.vue:53 (name)
            ->assertJsonPath('data.0.project.name', '(staging) twp1')
            ->assertJsonPath('data.1.project.name', 'twp1')
            ->assertJsonPath('data.2.project.name', 'plain');
    }

    /**
     * The Engine's `push` task runs on the target project, so the target says
     * which way a staging push went.
     */
    public function test_a_staging_push_names_its_direction(): void
    {
        $live = $this->project(10, 'twp1', 'twp1');
        $this->project(11, 'twp18669', null)->forceFill(['staging_of_id' => $live->id])->save();
        $this->fakeEngine([
            $this->engineTask(3, ['username' => 'twp18669', 'action' => 'push', 'job_type' => 'App\\Jobs\\PushState', 'details' => ['action' => 'push', 'source' => 'twp1', 'target' => 'twp18669']]),
            $this->engineTask(2, ['username' => 'twp1', 'action' => 'push', 'job_type' => 'App\\Jobs\\PushState', 'details' => ['action' => 'push', 'source' => 'twp18669', 'target' => 'twp1']]),
            $this->engineTask(1, ['username' => 'gone', 'action' => 'push', 'job_type' => 'App\\Jobs\\PushState']),
            $this->engineTask(0, ['username' => 'twp1']),
        ]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->signedIn()->getJson('/api/community/tasks')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/tasks-table.ts:154 (the action's label; the v1 SPA names the push direction)
            ->assertJsonPath('data.0.push_direction', 'to_staging')
            ->assertJsonPath('data.1.push_direction', 'to_live')
            ->assertJsonPath('data.2.push_direction', null)
            ->assertJsonPath('data.3.push_direction', null);
    }

    public function test_a_project_without_a_domain_has_a_null_domain(): void
    {
        $this->project(10, 'u10', 'Shop')->forceFill(['domain' => null])->save();
        $this->fakeEngine([$this->engineTask(1, ['username' => 'u10'])]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->signedIn()->getJson('/api/community/tasks')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/TaskProjectCell.vue:53 (domain is optional)
            ->assertJsonPath('data.0.project.domain', null);
    }

    public function test_the_error_of_a_failed_task_is_sanitised(): void
    {
        $this->fakeEngine([
            $this->engineTask(4, ['status' => 'failed', 'completed_at' => null, 'failed_at' => '2026-10-15T10:02:00.000000Z', 'details' => ['action' => 'deploy', 'error' => 'Build failed, see GET /api/tasks/48 for details']]),
            $this->engineTask(3, ['status' => 'failed', 'completed_at' => null, 'failed_at' => '2026-10-15T10:02:00.000000Z', 'details' => ['action' => 'deploy', 'error' => 'Build failed']]),
            $this->engineTask(2, ['status' => 'failed', 'completed_at' => null, 'failed_at' => '2026-10-15T10:02:00.000000Z', 'details' => ['action' => 'deploy', 'error' => '']]),
            $this->engineTask(1, ['status' => 'completed', 'details' => ['action' => 'deploy', 'error' => 'stale text']]),
        ]);
        Log::spy();

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $response = $this->signedIn()->getJson('/api/community/tasks')->assertOk();

        // The list is polled, so a redacted error is not logged on every read.
        Log::shouldNotHaveReceived('warning');
        // CA reads: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (status, error)
        $this->assertStringNotContainsString('/api/tasks', (string) $response->json('data.0.error'));
        $this->assertStringContainsString('Build failed', (string) $response->json('data.0.error'));
        $this->assertSame('Build failed', $response->json('data.1.error'));
        $this->assertNull($response->json('data.2.error'));
        $this->assertNull($response->json('data.3.error'));
    }

    public function test_the_create_deploy_of_a_project_whose_wordpress_install_failed_reads_failed(): void
    {
        $project = $this->project(10, 'u10', 'Shop');
        $this->travelTo('2026-10-15 10:00:30');
        WordPressInstall::query()->create(['application_id' => $project->id, 'status' => WordPressInstall::FAILED, 'error' => 'Server Error', 'params' => []]);
        $this->travelBack();
        $this->fakeEngine([$this->engineTask(1)]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $response = $this->signedIn()->getJson('/api/community/tasks')->assertOk();

        // CA reads: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (status, error)
        $this->assertSame('failed', $response->json('data.0.status'));
        $this->assertSame('The installation failed: Server Error', $response->json('data.0.error'));
    }

    public function test_the_create_deploy_of_a_project_whose_install_is_retried_reads_running(): void
    {
        $project = $this->project(10, 'u10', 'Shop');
        $this->travelTo('2026-10-15 10:00:30');
        WordPressInstall::query()->create(['application_id' => $project->id, 'status' => WordPressInstall::IN_PROGRESS, 'params' => []]);
        $this->travelBack();
        $this->fakeEngine([$this->engineTask(1)]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->signedIn()->getJson('/api/community/tasks')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/TasksTableCell.vue:135 (status, started_at, queued_at, finished_at)
            ->assertJsonPath('data.0.status', 'running')
            ->assertJsonPath('data.0.finished_at', null);
    }

    public function test_the_create_deploy_of_a_project_waiting_for_its_files_reads_running(): void
    {
        $project = $this->project(10, 'u10', 'Shop');
        $project->forceFill(['onboarding_files_at' => now()])->save();
        $this->fakeEngine([$this->engineTask(1)]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->signedIn()->getJson('/api/community/tasks')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/TasksTableCell.vue:135 (status, started_at, queued_at, finished_at)
            ->assertJsonPath('data.0.status', 'running')
            ->assertJsonPath('data.0.finished_at', null);
    }

    public function test_finished_at_falls_back_through_failed_at_and_cancelled_at(): void
    {
        $this->fakeEngine([
            $this->engineTask(3, ['completed_at' => '2026-10-15T10:01:00.000000Z', 'failed_at' => null, 'cancelled_at' => null]),
            $this->engineTask(2, ['status' => 'failed', 'completed_at' => null, 'failed_at' => '2026-10-15T10:02:00.000000Z']),
            $this->engineTask(1, ['status' => 'cancelled', 'completed_at' => null, 'cancelled_at' => '2026-10-15T10:03:00.000000Z']),
            $this->engineTask(0, ['status' => 'running', 'completed_at' => null, 'started_at' => null]),
        ]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->signedIn()->getJson('/api/community/tasks')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/TasksTableCell.vue:135 (status, started_at, queued_at, finished_at)
            ->assertJsonPath('data.0.finished_at', '2026-10-15T10:01:00.000000Z')
            ->assertJsonPath('data.1.finished_at', '2026-10-15T10:02:00.000000Z')
            ->assertJsonPath('data.2.finished_at', '2026-10-15T10:03:00.000000Z')
            ->assertJsonPath('data.3.finished_at', null)
            ->assertJsonPath('data.3.status', 'running')
            ->assertJsonPath('data.3.started_at', null)
            ->assertJsonPath('data.0.queued_at', '2026-10-15T10:00:00.000000Z');
    }

    public function test_the_filters_and_the_all_scope_reach_the_engine(): void
    {
        $this->fakeEngine([]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->signedIn()->getJson('/api/community/tasks?page=2&per_page=100&status=failed&action=git_pull')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 100);

        $this->assertEquals(
            ['page' => '2', 'per_page' => '100', 'status' => 'failed', 'action' => 'git_pull', 'scope' => 'all'],
            $this->engineQuery(),
        );
    }

    public function test_only_the_present_filters_are_sent_and_per_page_defaults_to_50(): void
    {
        $this->fakeEngine([]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        // CA reads: src/frontend/client-area/src/views/account/tasks/TasksView.vue:175 (meta.total beside the paging in meta)
        $this->signedIn()->getJson('/api/community/tasks')->assertOk()->assertJsonPath('meta.per_page', 50);

        $this->assertEquals(['per_page' => '50', 'scope' => 'all'], $this->engineQuery());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidQueries(): array
    {
        return [
            'unknown status' => ['status=bogus'],
            'per_page off the list' => ['per_page=500'],
            'page zero' => ['page=0'],
            'action with a slash' => ['action=a/b'],
            'over-long action' => ['action='.str_repeat('a', 65)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidQueries')]
    public function test_an_invalid_query_is_a_422_without_an_engine_call(string $query): void
    {
        $this->fakeEngine([]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->signedIn()->getJson('/api/community/tasks?'.$query)->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_an_engine_failure_renders_through_engine_errors(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
            'engine.example.com/api/tasks*' => Http::response(['message' => 'Server error'], 500),
        ]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->signedIn()->getJson('/api/community/tasks')
            ->assertStatus(502)
            // CA reads: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (Api.getErrorMessage reads `message`)
            ->assertJsonStructure(['message']);
    }

    public function test_a_guest_gets_401(): void
    {
        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $this->getJson('/api/community/tasks')->assertUnauthorized();
    }

    public function test_the_project_filter_asks_the_engine_for_that_project_only(): void
    {
        $shop = $this->project(10, 'u10', 'Shop');
        $this->fakeEngine([$this->engineTask(1, ['username' => 'u10'])]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (new: the Tasks view's project select sends `project`)
        $this->signedIn()->getJson('/api/community/tasks?project='.$shop->id)
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/TaskProjectCell.vue:53 (id)
            ->assertJsonPath('data.0.project.id', $shop->id);

        $this->assertEquals(['per_page' => '50', 'scope' => 'all', 'username' => 'u10'], $this->engineQuery());
    }

    public function test_an_unknown_project_is_a_404_without_a_task_read(): void
    {
        Http::fake([
            // The repository looks for a project it does not know on the Engine first.
            // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
            'engine.example.com/api/tasks*' => Http::response(['data' => [], 'links' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => 0]]),
        ]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (new: a deleted project answers 404, the view falls back to All)
        $this->signedIn()->getJson('/api/community/tasks?project=999')->assertNotFound();

        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/api/tasks'));
    }

    public function test_a_user_of_a_panel_with_several_users_sees_only_the_tasks_of_their_projects(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->project(10, 'alice1', 'Shop');
        $this->project(11, 'alice2', null);
        $this->project(12, 'bob1', 'Bob');
        // Alice owns alice1 and has alice2 shared with her; bob1 is Bob's.
        $this->bindMultiUserEdition([(int) $alice->getKey() => ['alice1', 'alice2'], (int) $bob->getKey() => ['bob1']]);
        $byProject = [
            'alice1' => [
                $this->engineTask(9, ['username' => 'alice1', 'queued_at' => '2026-10-15T10:09:00.000000Z']),
                $this->engineTask(4, ['username' => 'alice1', 'queued_at' => '2026-10-15T10:04:00.000000Z']),
            ],
            'alice2' => [
                $this->engineTask(7, ['username' => 'alice2', 'queued_at' => '2026-10-15T10:07:00.000000Z', 'status' => 'failed', 'completed_at' => null, 'failed_at' => '2026-10-15T10:08:00.000000Z', 'details' => ['action' => 'deploy', 'error' => 'Build failed']]),
            ],
            'bob1' => [
                $this->engineTask(8, ['username' => 'bob1', 'queued_at' => '2026-10-15T10:08:00.000000Z']),
            ],
        ];
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
            'engine.example.com/api/tasks*' => function (Request $request) use ($byProject) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $tasks = $byProject[$query['username'] ?? ''] ?? [];

                // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
                return Http::response([
                    'data' => $tasks,
                    'links' => [],
                    'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => count($tasks)],
                ]);
            },
        ]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (new: the Tasks page of every edition)
        $response = $this->actingAs($alice)->getJson('/api/community/tasks')->assertOk();

        // Newest first across her projects; Bob's task never appears.
        $this->assertSame([9, 7, 4], array_column($response->json('data'), 'id'));
        // CA reads: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:62 (data), :276 (meta.total), :277 (meta.last_page)
        $response->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => 3])
            // CA reads: src/frontend/client-area/src/views/account/tasks/TaskProjectCell.vue:53 (name), :19 (domain)
            ->assertJsonPath('data.0.project.name', 'Shop')
            ->assertJsonPath('data.1.project.name', 'alice2')
            ->assertJsonPath('data.1.error', 'Build failed')
            ->assertJsonPath('data.1.finished_at', '2026-10-15T10:08:00.000000Z');
        $this->assertSame(
            ['id', 'action', 'push_direction', 'job_type', 'status', 'username', 'project', 'error', 'queued_at', 'started_at', 'finished_at'],
            array_keys($response->json('data.0')),
        );

        // One read per project of hers, each with the Engine's filter for that project; none for Bob's or the whole Engine.
        $asked = [];
        foreach (Http::recorded() as [$request]) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $asked[] = $query;
        }
        $this->assertEquals([
            ['scope' => 'all', 'username' => 'alice1', 'per_page' => '50', 'page' => '1'],
            ['scope' => 'all', 'username' => 'alice2', 'per_page' => '50', 'page' => '1'],
        ], $asked);
    }

    public function test_a_user_of_a_panel_with_several_users_pages_and_filters_across_their_projects(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $this->project(10, 'alice1', 'Shop');
        $this->project(11, 'alice2', 'Blog');
        $this->bindMultiUserEdition([(int) $alice->getKey() => ['alice1', 'alice2']]);
        // alice1 has 20 failed tasks (ids 40..21), alice2 10 (ids 20..11), each newer id queued later.
        $tasks = [];
        foreach (['alice1' => range(40, 21), 'alice2' => range(20, 11)] as $username => $ids) {
            foreach ($ids as $id) {
                $tasks[$username][] = $this->engineTask($id, ['username' => $username, 'status' => 'failed', 'queued_at' => sprintf('2026-10-15T10:%02d:00.000000Z', $id)]);
            }
        }
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
            'engine.example.com/api/tasks*' => function (Request $request) use ($tasks) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $all = $tasks[$query['username'] ?? ''] ?? [];
                $perPage = (int) $query['per_page'];

                // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
                return Http::response([
                    'data' => array_slice($all, ((int) $query['page'] - 1) * $perPage, $perPage),
                    'links' => [],
                    'meta' => ['current_page' => (int) $query['page'], 'last_page' => max(1, (int) ceil(count($all) / $perPage)), 'per_page' => $perPage, 'total' => count($all)],
                ]);
            },
        ]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (new: the Tasks page of every edition)
        $response = $this->actingAs($alice)->getJson('/api/community/tasks?page=2&per_page=15&status=failed')->assertOk();

        // CA reads: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:62 (data), :276 (meta.total), :277 (meta.last_page)
        $response->assertJsonPath('meta', ['current_page' => 2, 'last_page' => 2, 'per_page' => 15, 'total' => 30]);
        $this->assertSame(range(25, 11), array_column($response->json('data'), 'id'));
        foreach (Http::recorded() as [$request]) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame('failed', $query['status']);
            $this->assertSame('30', $query['per_page']);
        }
    }

    public function test_a_user_of_a_panel_with_several_users_cannot_filter_by_another_users_project(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->project(10, 'alice1', 'Shop');
        $bobs = $this->project(12, 'bob1', 'Bob');
        $this->bindMultiUserEdition([(int) $alice->getKey() => ['alice1'], (int) $bob->getKey() => ['bob1']]);
        $this->fakeEngine([$this->engineTask(1, ['username' => 'bob1'])]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (new: `project` names one of the user's projects)
        $this->actingAs($alice)->getJson('/api/community/tasks?project='.$bobs->id)->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_a_user_without_projects_gets_an_empty_list_without_an_engine_call(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $this->project(12, 'bob1', 'Bob');
        $this->bindMultiUserEdition([(int) $alice->getKey() => []]);
        $this->fakeEngine([$this->engineTask(1, ['username' => 'bob1'])]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (new: the Tasks page of every edition)
        $this->actingAs($alice)->getJson('/api/community/tasks')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:62 (data), :276 (meta.total), :277 (meta.last_page)
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => 0]);

        Http::assertNothingSent();
    }

    public function test_with_several_engines_a_task_id_names_its_engine_and_a_failing_engine_is_left_out(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $this->project(10, 'alice1', 'Shop');
        $this->project(11, 'alice2', 'Blog')->forceFill(['engine_id' => 7])->save();
        $this->project(12, 'alice3', 'Wiki')->forceFill(['engine_id' => 8])->save();
        $this->bindMultiUserEdition([(int) $alice->getKey() => ['alice1', 'alice2', 'alice3']]);
        $this->app->instance(EngineResolver::class, new class implements EngineResolver
        {
            public function forEngine(int $engineId): EngineClient
            {
                return new EngineClient(new EngineConnection($engineId, 'https://engine-'.$engineId.'.example.com/api', 'token'));
            }

            public function defaultEngineId(): int
            {
                return EngineConnection::DEFAULT_ID;
            }

            public function engineIds(): array
            {
                return [EngineConnection::DEFAULT_ID, 7, 8];
            }
        });
        $page = static fn (array $tasks): array => [
            'data' => $tasks,
            'links' => [],
            'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => count($tasks)],
        ];
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
            'engine-'.EngineConnection::DEFAULT_ID.'.example.com/api/tasks*' => Http::response($page([$this->engineTask(5, ['username' => 'alice1', 'queued_at' => '2026-10-15T10:05:00.000000Z'])])),
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
            'engine-7.example.com/api/tasks*' => Http::response($page([$this->engineTask(5, ['username' => 'alice2', 'queued_at' => '2026-10-15T10:06:00.000000Z'])])),
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index, core/app/Http/Resources/TaskSummaryResource.php:14-25 items in a paginated `{data, links, meta}`
            'engine-8.example.com/api/tasks*' => Http::response(['message' => 'Server error'], 500),
        ]);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58 (new: the Tasks page of every edition)
        $this->actingAs($alice)->getJson('/api/community/tasks')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/TaskDetails.vue:116 (project, username); the id is the row's key
            ->assertJsonPath('data.0.id', '7:5')
            ->assertJsonPath('data.0.project.name', 'Blog')
            ->assertJsonPath('data.1.id', EngineConnection::DEFAULT_ID.':5')
            ->assertJsonPath('data.1.project.name', 'Shop')
            ->assertJsonPath('meta.total', 2);
    }

    /**
     * The Engine's task (`TaskResource`) and the log page after it.
     *
     * @param  array<string, mixed>  $task
     */
    private function fakeTaskLog(string $host, array $task, int $afterId = 0): void
    {
        $id = $task['id'];
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:222 -> logs, core/app/Http/Resources/TaskLogCollection.php:20-28
            $host.'/api/tasks/'.$id.'/logs*' => Http::response([
                'data' => [
                    ['id' => $afterId + 1, 'log' => 'Restoring the files', 'level' => null, 'stage' => null, 'created_at' => '2026-10-15T10:00:06.000000Z'],
                    ['id' => $afterId + 2, 'log' => 'Left /home/u10/.wp-cli as it was: the account does not own it', 'level' => null, 'stage' => null, 'created_at' => '2026-10-15T10:00:07.000000Z'],
                ],
                'meta' => ['next_after_id' => $afterId + 2, 'task_status' => $task['status']],
            ]),
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> show, core/app/Http/Resources/TaskResource.php:15-37
            $host.'/api/tasks/'.$id => Http::response(['data' => $task + ['logs' => [], 'next_after_id' => 0]]),
        ]);
    }

    public function test_the_owner_reads_the_log_of_any_task_of_the_engine(): void
    {
        $this->fakeTaskLog('engine.example.com', $this->engineTask(42, ['username' => null, 'action' => 'restore_backup']), 10);

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:85 (new: the expanded row of the Tasks page)
        $this->signedIn()->getJson('/api/community/tasks/42/logs?after_id=10')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:92 (new: the log lines of the expanded row)
            ->assertExactJson(['data' => [
                'id' => '42',
                'status' => 'completed',
                'lines' => [
                    ['id' => 11, 'log' => 'Restoring the files', 'level' => null, 'stage' => null, 'created_at' => '2026-10-15T10:00:06.000000Z'],
                    ['id' => 12, 'log' => 'Left /home/u10/.wp-cli as it was: the account does not own it', 'level' => null, 'stage' => null, 'created_at' => '2026-10-15T10:00:07.000000Z'],
                ],
                'next_after_id' => 12,
            ]]);

        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/api/tasks/42/logs')
            && str_contains($request->url(), 'after_id=10'));
    }

    public function test_an_unknown_task_or_a_bad_id_is_a_404(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> show (404 for an unknown id)
            'engine.example.com/api/tasks/*' => Http::response(['message' => 'Not found.'], 404),
        ]);
        $client = $this->signedIn();

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:85 (new: the expanded row of the Tasks page)
        $client->getJson('/api/community/tasks/42/logs')->assertNotFound();
        // A row id of another Engine (only one is configured) is not read.
        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:85 (new: the expanded row of the Tasks page)
        $client->getJson('/api/community/tasks/9:42/logs')->assertNotFound();
        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:85 (new: the expanded row of the Tasks page)
        $client->getJson('/api/community/tasks/42/logs?after_id=-1')->assertStatus(422);
        Http::assertSentCount(1);
    }

    public function test_a_user_of_a_panel_with_several_users_reads_only_the_log_of_a_task_of_their_projects(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->project(10, 'alice1', 'Shop');
        $this->project(12, 'bob1', 'Bob');
        $this->bindMultiUserEdition([(int) $alice->getKey() => ['alice1'], (int) $bob->getKey() => ['bob1']]);
        $this->fakeTaskLog('engine.example.com', $this->engineTask(8, ['username' => 'bob1', 'action' => 'restore_backup']));

        // Bob's task is not Alice's: the same 404 as an unknown one, and no log is read.
        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:85 (new: the expanded row of the Tasks page)
        $this->actingAs($alice)->getJson('/api/community/tasks/8/logs')->assertNotFound();
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/logs'));

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:85 (new: the expanded row of the Tasks page)
        $this->actingAs($bob)->getJson('/api/community/tasks/8/logs')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/TaskDetails.vue:116 (new: the log lines of the expanded row)
            ->assertJsonPath('data.id', '8')
            ->assertJsonPath('data.lines.1.log', 'Left /home/u10/.wp-cli as it was: the account does not own it');
    }

    public function test_with_several_engines_the_log_is_read_on_the_engine_the_row_id_names(): void
    {
        $this->configureEngine();
        $alice = User::factory()->create();
        $this->project(10, 'alice1', 'Shop');
        $this->project(11, 'alice2', 'Blog')->forceFill(['engine_id' => 7])->save();
        $this->bindMultiUserEdition([(int) $alice->getKey() => ['alice1', 'alice2']]);
        $this->app->instance(EngineResolver::class, new class implements EngineResolver
        {
            public function forEngine(int $engineId): EngineClient
            {
                return new EngineClient(new EngineConnection($engineId, 'https://engine-'.$engineId.'.example.com/api', 'token'));
            }

            public function defaultEngineId(): int
            {
                return EngineConnection::DEFAULT_ID;
            }

            public function engineIds(): array
            {
                return [EngineConnection::DEFAULT_ID, 7];
            }
        });
        $this->fakeTaskLog('engine-7.example.com', $this->engineTask(5, ['username' => 'alice2']));

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:85 (new: the expanded row of the Tasks page)
        $this->actingAs($alice)->getJson('/api/community/tasks/7:5/logs')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/tasks/TaskDetails.vue:116 (new: the log lines of the expanded row)
            ->assertJsonPath('data.id', '7:5')
            ->assertJsonPath('data.next_after_id', 2);
        // A plain id is ambiguous with several Engines.
        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:85 (new: the expanded row of the Tasks page)
        $this->actingAs($alice)->getJson('/api/community/tasks/5/logs')->assertNotFound();
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), 'engine-'.EngineConnection::DEFAULT_ID.'.example.com'));
    }

    public function test_the_route_is_throttled_at_120_a_minute(): void
    {
        $this->fakeEngine([]);
        $client = $this->signedIn();
        for ($i = 0; $i < 120; $i++) {
            // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
            $client->getJson('/api/community/tasks')->assertOk();
        }

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:58
        $client->getJson('/api/community/tasks')->assertStatus(429);
    }
}
