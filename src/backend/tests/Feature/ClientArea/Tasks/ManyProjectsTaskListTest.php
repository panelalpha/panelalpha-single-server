<?php

namespace Tests\Feature\ClientArea\Tasks;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\ClientArea\Tasks\ProjectTaskList;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Tasks page of a client with many projects: the Engine lists tasks per
 * project or all of them, so the page reads whichever takes fewer calls, and
 * shows the same rows and totals either way.
 */
final class ManyProjectsTaskListTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const int PROJECTS = 40;

    /** @var list<array<string, mixed>> the Engine's tasks, newest first */
    private array $tasks = [];

    /** @var list<array<string, string>> the query of every task list the Engine was asked for */
    private array $asked = [];

    /** How many pages the Engine says its whole list has beyond the ones with tasks. */
    private int $otherPages = 0;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->configureEngine();
        $this->user = User::factory()->create();
        $projects = [];
        foreach (range(1, self::PROJECTS) as $i) {
            $projects[] = $this->engineProject($i, "site{$i}");
            $this->tasks[] = self::task(1000 + $i, "site{$i}", $i % 2 === 0 ? 'completed' : 'failed');
            // Another client's project and the Engine's own work.
            $this->tasks[] = self::task(2000 + $i, "other{$i}", 'completed');
            $this->tasks[] = self::task(3000 + $i, null, 'completed');
        }
        usort($this->tasks, static fn (array $a, array $b): int => $b['id'] <=> $a['id']);
        // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => $projects])]);
        app(ApplicationSynchronizer::class)->sync(1);
        // Engine: core/app/Http/Controllers/TaskController.php:119 -> index
        Http::fake(['engine.example.com/api/tasks*' => $this->taskList(...)]);
    }

    public function test_many_projects_are_read_from_the_whole_list_in_one_call(): void
    {
        $answer = $this->page(['page' => 1, 'per_page' => 15]);

        $this->assertSame([['scope' => 'all', 'per_page' => '200', 'page' => '1']], $this->asked);
        $this->assertSame(range(1040, 1026), array_column($answer['data'], 'id'));
        $this->assertSame(['current_page' => 1, 'last_page' => 3, 'per_page' => 15, 'total' => self::PROJECTS], $answer['meta']);
    }

    public function test_the_filters_and_the_last_page_hold_for_the_whole_list(): void
    {
        $answer = $this->page(['page' => 2, 'per_page' => 15, 'status' => 'failed']);

        $this->assertSame([['scope' => 'all', 'status' => 'failed', 'per_page' => '200', 'page' => '1']], $this->asked);
        $this->assertSame([1009, 1007, 1005, 1003, 1001], array_column($answer['data'], 'id'));
        $this->assertSame(20, $answer['meta']['total']);
    }

    public function test_a_server_with_far_more_tasks_is_asked_for_each_project(): void
    {
        $this->otherPages = 50;

        $answer = $this->page(['page' => 1, 'per_page' => 15]);

        $this->assertCount(1 + self::PROJECTS, $this->asked);
        $this->assertSame(range(1040, 1026), array_column($answer['data'], 'id'));
        $this->assertSame(self::PROJECTS, $answer['meta']['total']);
    }

    public function test_a_task_that_moved_to_the_next_page_counts_once(): void
    {
        $this->otherPages = 1;

        $answer = $this->page(['page' => 1, 'per_page' => 50]);

        $this->assertCount(2, $this->asked);
        $this->assertSame(range(1040, 1001), array_column($answer['data'], 'id'));
        $this->assertSame(self::PROJECTS, $answer['meta']['total']);
    }

    /**
     * @param  array<string, int|string>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    private function page(array $filters): array
    {
        return app(ProjectTaskList::class)->page($this->user, $filters);
    }

    /**
     * The Engine's list: a page after the last one with tasks repeats the
     * tasks that moved there.
     */
    private function taskList(HttpRequest $request): mixed
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $this->asked[] = $query;
        $rows = array_values(array_filter($this->tasks, static fn (array $task): bool => (! isset($query['username']) || $task['username'] === $query['username'])
            && (! isset($query['status']) || $task['status'] === $query['status'])));
        $whole = ! isset($query['username']);

        // Engine: core/app/Http/Controllers/TaskController.php:119 -> index, core/app/Http/Resources/TaskSummaryResource.php items in a paginated `{data, links, meta}`
        return Http::response([
            'data' => array_slice($rows, 0, (int) $query['per_page']),
            'links' => [],
            'meta' => ['current_page' => (int) $query['page'], 'last_page' => 1 + ($whole ? $this->otherPages : 0), 'per_page' => (int) $query['per_page'], 'total' => count($rows)],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function task(int $id, ?string $username, string $status): array
    {
        $at = '2026-10-15T10:'.sprintf('%02d', $id % 100).':00.000000Z';

        return [
            'id' => $id, 'job_id' => null, 'queue' => 'default', 'job_type' => 'App\\Jobs\\DeployProject', 'status' => $status,
            'details' => ['action' => 'deploy'], 'username' => $username, 'pid' => null, 'pid_start_time' => null,
            'queued_at' => $at, 'started_at' => $at, 'completed_at' => $at, 'failed_at' => null, 'cancelled_at' => null,
            'action' => 'deploy', 'created_by_token_id' => 1,
        ];
    }
}
