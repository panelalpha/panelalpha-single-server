<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\Application\DeleteProjectJob;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use Tests\TestCase;

/**
 * "Cancel Installation" sends a plain `DELETE /projects/{id}` while the WordPress
 * install runs, and the Engine refuses to delete a busy project. A delete during an
 * install is accepted (202) and left to DeleteProjectJob, as with `defer_while_busy`.
 */
class CancelInstallationDeleteTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_delete_while_the_install_runs_is_accepted_and_queued(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        WordPressInstall::query()->create(['application_id' => $application->id, 'status' => WordPressInstall::IN_PROGRESS, 'params' => []]);

        Queue::fake();
        // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject (a busy project is refused as it stands)
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => 'The project is busy.'], 409)]);

        $this->actingAs($user)
        // CA: src/mixins/InstanceActionsMixin.js:386
        // CA: src/frontend/client-area/src/entities/project/instance-row-actions.ts:575 (Cancel Installation)
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(202)
        // CA reads: src/mixins/InstanceActionsMixin.js:387
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:577 (a 2xx is the cancel done)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('applications', ['id' => $application->id]);
        Queue::assertPushed(DeleteProjectJob::class, fn (DeleteProjectJob $job): bool => $job->applicationId === $application->id);
    }

    /** With no install running, a busy Engine's refusal is still the answer to a plain delete. */
    public function test_a_busy_delete_without_a_running_install_is_still_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        WordPressInstall::query()->create(['application_id' => $application->id, 'status' => WordPressInstall::FINISHED, 'params' => []]);

        Queue::fake();
        // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject (a busy project is refused as it stands)
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => 'The project is busy.'], 409)]);

        $this->actingAs($user)
        // CA: src/mixins/InstanceActionsMixin.js:386
        // CA: src/frontend/client-area/src/entities/project/instance-row-actions.ts:575 (Cancel Installation)
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertStatus(409);

        $this->assertDatabaseHas('applications', ['id' => $application->id]);
        Queue::assertNotPushed(DeleteProjectJob::class);
    }
}
