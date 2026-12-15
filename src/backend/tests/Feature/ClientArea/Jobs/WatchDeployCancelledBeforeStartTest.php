<?php

namespace Tests\Feature\ClientArea\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\DeployLogUpdated;
use PanelAlpha\ClientArea\Jobs\Application\WatchDeployJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\DeployTaskTail;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use Tests\TestCase;

/**
 * A deploy cancelled before it started is kept as `cancelled` with no error.
 */
class WatchDeployCancelledBeforeStartTest extends TestCase
{
    use JobFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Event::fake([ClientAreaNotificationRequested::class, DeployLogUpdated::class]);
    }

    private function watch(Application $application): void
    {
        Queue::fake();
        (new WatchDeployJob(
            $application->id,
            7,
            'user.instance.redeploy_finished',
            'user.instance.redeploy_failed',
            startedAt: now()->getTimestamp(),
        ))->handle(app(ApplicationSynchronizer::class));
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function fakeTask(string $status, array $details): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:222-232 -> TaskController::logs (an empty page)
            'engine.example.com/api/tasks/7/logs*' => Http::response(['data' => [], 'meta' => ['next_after_id' => 0, 'task_status' => $status]]),
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
            'engine.example.com/api/tasks/7*' => Http::response(['data' => ['id' => 7, 'status' => $status, 'details' => $details]]),
        ]);
    }

    public function test_a_task_cancelled_before_its_deploy_started_is_kept_as_cancelled_without_a_failure(): void
    {
        $application = $this->bareApplication();
        $this->fakeProjectListing();
        $this->fakeTask('cancelled', []);

        $this->watch($application);

        $tail = DeployTaskTail::query()->sole();
        $this->assertSame('cancelled', $tail->status);
        $this->assertNull($tail->error);
    }

    public function test_a_task_that_failed_without_any_message_still_says_it_failed_before_it_started(): void
    {
        $application = $this->bareApplication();
        $this->fakeProjectListing();
        $this->fakeTask('failed', []);

        $this->watch($application);

        $tail = DeployTaskTail::query()->sole();
        $this->assertSame('failed', $tail->status);
        $this->assertSame('The deploy failed before it started.', $tail->error);
    }
}
