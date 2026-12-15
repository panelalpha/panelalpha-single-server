<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A files project whose archive never arrived (the upload was refused, or the
 * client left the onboarding after the domain step): the Engine serves its
 * placeholder page and keeps the create deploy `waiting`, so the list and the
 * project page warn instead of showing an active, working site.
 */
class WaitingForFilesRunStateTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_files_project_still_waiting_for_its_archive_does_not_read_as_a_working_site(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'corrupt', ['details' => ['template' => 'dind'], 'app' => ['status' => 'none']]);
        $application->forceFill(['onboarding_files_at' => now()])->save();
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (the waiting create deploy)
        Http::fake(['engine.example.com/api/projects/*/deploys*' => Http::response(['data' => []])]);

        $warning = 'The project is waiting for its files: nothing was deployed yet. Upload a .zip or .tar.gz archive to finish the deployment.';

        // CA: src/frontend/client-area/src/views/projects/instances.api.ts:70
        // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the list item; `status_warnings` at :19)
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14
            ->assertJsonPath('data.0.status', 'active')
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14
            ->assertJsonPath('data.0.display_status', 'running_with_errors')
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:19
            ->assertJsonPath('data.0.status_warnings', [$warning]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the project page)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14
            ->assertJsonPath('data.display_status', 'running_with_errors')
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:19
            ->assertJsonPath('data.status_warnings', [$warning]);
    }
}
