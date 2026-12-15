<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\Application\WatchDeployJob;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A redeploy of a project the Engine is still creating is a 409 naming the
 * running first deploy, not "only available for container projects": the
 * mirror can have the project before its payload names the container.
 */
final class RedeployFirstDeployTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_redeploy_during_the_first_deploy_says_the_first_deploy_runs(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $application->forceFill(['status' => 'pending'])->save();

        Queue::fake();
        Http::fake();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
            ->postJson("/api/projects/{$application->id}/redeploy", [])
            ->assertStatus(409)
        // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55
            ->assertJsonPath('message', 'The project\'s first deploy has not finished yet. Try again once it has.');

        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
        Queue::assertNotPushed(WatchDeployJob::class);
    }
}
