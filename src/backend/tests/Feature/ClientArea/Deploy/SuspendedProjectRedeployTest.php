<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `POST /projects/{id}/redeploy` on a project the Engine reports suspended
 * answers 403 and starts nothing: the Engine built it beside the suspension
 * page and reported the 503 as the application's fault.
 */
class SuspendedProjectRedeployTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_suspended_project_is_not_redeployed(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', [
            'status' => 'suspended',
            'details' => ['template' => 'dind', 'git_repo' => 'https://github.com/acme/site', 'git_branch' => 'main'],
        ]);
        Http::preventStrayRequests();

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:70 (the git redeploy of a Docker project)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/redeploy", [])
            // CA reads: src/frontend/client-area/src/views/projects/project/general/modals/GitRedeployModal.vue:477-485 (the refusal's `message` under the form and in the alert)
            ->assertForbidden()
            ->assertJsonPath('message', 'This project is suspended.');

        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }
}
