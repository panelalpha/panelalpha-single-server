<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Jobs\Application\DeleteProjectJob;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\PendingProjectDelete;
use Tests\TestCase;

/**
 * A delete a busy project left to DeleteProjectJob is accepted, queued and logged once: asked for again meanwhile, it
 * is the "is being deleted" 409. Once the job gave up, the project can be deleted again.
 */
final class DeferredDeleteOnceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private User $user;

    private Application $project;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->user = User::factory()->create();
        $this->project = $this->syncedApplication($this->user);
        Queue::fake();
        // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject (a busy project is refused as it stands)
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => 'The project is busy.'], 409)]);
    }

    public function test_a_second_delete_while_the_first_waits_is_refused_and_not_logged(): void
    {
        $this->deleteProject()->assertStatus(202);
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:577
        $this->deleteProject()->assertStatus(409)->assertJsonPath('message', "Project 'site1' is being deleted. Wait for it to finish.");

        Queue::assertPushed(DeleteProjectJob::class, 1);
        $this->assertSame(1, ActivityLog::query()->where('action', 'user.instance.delete')->count());
    }

    public function test_the_project_can_be_deleted_again_after_the_job_failed(): void
    {
        $this->deleteProject()->assertStatus(202);
        Queue::pushed(DeleteProjectJob::class)->sole()->failed(new \RuntimeException('The worker was killed.'));

        $this->deleteProject()->assertStatus(202);
    }

    /** A request that died in the Engine's teardown leaves a mark no job works on. */
    public function test_a_mark_of_a_request_that_died_does_not_stop_a_new_delete(): void
    {
        PendingProjectDelete::mark($this->project->id);

        $this->deleteProject()->assertStatus(202);
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function deleteProject(): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/project/instance-row-actions.ts:575 (Cancel Installation)
        return $this->actingAs($this->user)->deleteJson("/api/projects/{$this->project->id}", ['confirm' => true, 'defer_while_busy' => true]);
    }
}
