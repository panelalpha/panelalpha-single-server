<?php

namespace Tests\Feature\ClientArea\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\FirstDeploy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An Engine restart cut off the create of the project WordPress goes into. The
 * install fails with that reason, so its retry sets the project up again;
 * installed all the same, it left a site that reads as failed with no retry.
 */
final class InstallAfterBrokenCreateTest extends TestCase
{
    use JobFixtures, RefreshDatabase;

    private const string INTERRUPTED = 'The deploy stopped without finishing. Deploy again to retry.';

    public function test_wordpress_is_not_installed_into_a_project_whose_create_broke_off(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        Http::preventStrayRequests();
        $application = $this->bareApplication(['status' => 'pending']);
        $install = WordPressInstall::query()->create(['application_id' => $application->id, 'status' => WordPressInstall::IN_PROGRESS, 'params' => ['admin_password' => 'Secret-pass-1']]);
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (the create task was closed as cancelled, so none is active)
            'engine.example.com/api/tasks*' => Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]]),
            // Engine: core/app/Http/Controllers/UserController.php:1176 -> show
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['details' => ['deployment_status' => 'failed', 'error' => self::INTERRUPTED]])]),
        ]);

        InstallWordPressJob::dispatchSync($application->id);

        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
        $install->refresh();
        $this->assertSame([WordPressInstall::FAILED, self::INTERRUPTED], [$install->status, $install->error]);
        Event::assertDispatched(ClientAreaNotificationRequested::class, static fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FAILED_TYPE);
    }

    /**
     * @param  array<string, mixed>  $task
     */
    #[DataProvider('setupTasks')]
    public function test_a_project_only_the_setup_task_says_failed_gets_no_wordpress_and_a_way_out(array $task, string $reason): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        Http::preventStrayRequests();
        $application = $this->bareApplication(['status' => 'pending']);
        $install = WordPressInstall::query()->create(['application_id' => $application->id, 'status' => WordPressInstall::IN_PROGRESS, 'params' => ['admin_password' => 'Secret-pass-1']]);
        $this->fakeProjectListing(['app' => ['status' => 'none']]);
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (none active; the whole list newest first)
            'engine.example.com/api/tasks*' => static fn (Request $request) => Http::response(($request->data()['status'] ?? null) === 'active'
                ? ['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]]
                : ['data' => [
                    ['id' => 10, 'job_type' => 'App\\Jobs\\ApplyLimits', 'status' => 'completed', 'username' => 'site1', 'details' => []],
                    ['id' => 9, 'username' => 'site1'] + $task,
                    ['id' => 8, 'job_type' => 'App\\Jobs\\DeployProject', 'status' => 'completed', 'username' => 'site1', 'details' => []],
                ], 'meta' => ['last_page' => 1, 'total' => 3]]),
            // Engine: core/app/Http/Controllers/UserController.php:1176 -> show (the create recorded no outcome)
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['app' => ['status' => 'none']])]),
        ]);

        InstallWordPressJob::dispatchSync($application->id);

        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
        $install->refresh();
        $this->assertSame([WordPressInstall::FAILED, $reason], [$install->status, $install->error]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function setupTasks(): array
    {
        return [
            'the create' => [
                ['job_type' => 'App\\Jobs\\DeployProject', 'status' => 'failed', 'details' => ['error' => "pa-root: No usable temporary directory found in ['/tmp', '/var/tmp']"]],
                FirstDeploy::NOT_SET_UP,
            ],
            'the rebuild of a retry' => [
                ['job_type' => 'App\\Jobs\\RebuildProject', 'status' => 'failed', 'details' => ['problems' => [['code' => 'rebuild_failed']]]],
                FirstDeploy::NOT_SET_UP,
            ],
        ];
    }
}
