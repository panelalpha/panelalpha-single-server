<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Projects\RunState;
use Tests\TestCase;

/**
 * A redeploy that fails after a partial deploy leaves that partial version
 * serving. The Engine records the failure next to the warnings it already had
 * (`FailureRetention::failedDetails()` merges `deployment_status: failed` and
 * `deployed_before` into the details), so the project still runs with those
 * errors rather than reading as active.
 */
class FailedRedeployWarningsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string PLACEHOLDER = 'The site answers, but it is serving the PanelAlpha placeholder rather than your application.';

    public function test_a_failed_redeploy_after_a_partial_deploy_keeps_its_warnings(): void
    {
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
        Http::fake(['engine.example.com/api/projects/*/deploys*' => Http::response(['data' => []])]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'ct1', [
            'app' => ['status' => 'failed'],
            'details' => [
                'template' => 'dind',
                'deployment_status' => 'failed',
                'deployed_before' => true,
                'error' => 'The deploy stopped without finishing: the engine process running it is gone.',
                'deployment_warnings' => [
                    ['code' => 'not_placeholder', 'message' => self::PLACEHOLDER, 'hints' => []],
                ],
            ],
        ]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/views/account/services/use-service-projects.ts:42 (the project page)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.status_warnings', [self::PLACEHOLDER]);
    }
}
