<?php

namespace Tests\Feature\ClientArea\Git;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * While a git project's first deploy still prepares its container, git cannot
 * run there and the Engine says so with an error. The Git state is then the
 * empty one, as the live deploy log answers in the same window, not a 502
 * with the Engine's sentence.
 */
class GitStateDuringFirstDeployTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string NOT_RUNNING = "Git could not run: the project's container is not running (container site1 is not running)";

    public function test_the_git_state_during_the_first_deploy_is_the_empty_state_not_an_engine_error(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $this->fakeEngineDeploys('site1', [$this->engineDeploy(['status' => 'running', 'finished_at' => null, 'kind' => 'deploy', 'action' => 'deploy'])]);
        // Engine: core/app/Http/Controllers/User/GitController.php:86 -> GitController::status (git's own failure in a container that is not up yet)
        Http::fake(['engine.example.com/api/projects/site1/git/status' => Http::response(['message' => self::NOT_RUNNING], 500)]);
        $application = $this->syncedApplication($user, 'site1', [
            'created_at' => now()->toJSON(),
            'details' => ['template' => 'dind', 'git_repo' => 'https://github.com/acme/site', 'git_branch' => 'main'],
        ]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:37
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/GitView.vue:1231,797,806,831,913,916 (`connected`, `local_repository_exists`, `async_status.git_auto_deploy`, `drift_status`, `connection_health`)
            ->getJson("/api/projects/{$application->id}/git")
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.repo_url', 'https://github.com/acme/site')
            ->assertDontSee('container site1');
    }
}
