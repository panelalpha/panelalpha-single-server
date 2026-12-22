<?php

namespace Tests\Feature\ClientArea\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\Application\CopyAcrossServersJob;
use PanelAlpha\ClientArea\Models\Application;
use Tests\TestCase;

/**
 * A copy onto another server that ends before it was filled: its empty
 * project goes, also when the Engine is still making it and refuses the first
 * delete.
 */
final class CopyAcrossServersDiscardTest extends TestCase
{
    use JobFixtures, RefreshDatabase;

    private const int GONE = 999;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_a_busy_empty_project_is_deleted_once_the_engine_is_done_with_it(): void
    {
        $copy = $this->bareApplication();
        // Engine: core/app/Http/Controllers/UserController.php:1203 -> destroy, refused with 409 while a task of the project runs
        Http::fakeSequence('engine.example.com/api/projects/*')
            // Engine: core/app/Exceptions/ProjectBusyException.php:93 (409, a deploy task of the project runs)
            ->push(['message' => "Project 'site1' is busy: deploy task 39 is running", 'code' => 'project_busy_task', 'task_id' => 39], 409)
            // Engine: core/app/Http/Controllers/UserController.php:1203 -> destroy
            ->push(['data' => ['id' => 91, 'status' => 'queued']], 202);

        $this->handleJob(new CopyAcrossServersJob(self::GONE, $copy->id));

        $this->assertNotNull($copy->fresh());
        $next = null;
        Queue::assertPushed(CopyAcrossServersJob::class, static function (CopyAcrossServersJob $job) use (&$next): bool {
            $next = $job;

            return $job->delay !== null;
        });
        $this->assertInstanceOf(CopyAcrossServersJob::class, $next);

        $this->handleJob($next);

        $this->assertNull($copy->fresh());
        Queue::assertPushed(CopyAcrossServersJob::class, 1);
    }

    public function test_an_empty_project_the_engine_refuses_to_delete_stays_listed(): void
    {
        $copy = $this->bareApplication();
        // Engine: core/app/Http/Controllers/UserController.php:1203 -> destroy
        Http::fake(['engine.example.com/api/projects/*' => Http::response(['message' => 'Not allowed.'], 403)]);

        $this->handleJob(new CopyAcrossServersJob(self::GONE, $copy->id));

        $this->assertInstanceOf(Application::class, $copy->fresh());
        Queue::assertNothingPushed();
    }

    private function handleJob(CopyAcrossServersJob $job): void
    {
        app()->call([$job, 'handle']);
    }
}
