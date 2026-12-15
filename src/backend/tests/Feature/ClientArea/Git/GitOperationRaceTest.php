<?php

namespace Tests\Feature\ClientArea\Git;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\GitService;
use PanelAlpha\ClientArea\Support\EngineText;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A second git connect or push while the first still runs is told the project is busy and never reaches the
 * Engine, where git would fail on `remote origin already exists` or `index.lock`.
 */
class GitOperationRaceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        return $this->syncedApplication($user);
    }

    public function test_a_push_while_another_git_operation_of_the_project_runs_is_refused_as_busy(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/GitController.php:367 -> GitController::push
        Http::fake(['engine.example.com/api/projects/site1/git/push' => Http::response(['data' => ['nothing_to_push' => true]])]);
        $running = Cache::lock(GitService::operationLockKey($application->id), 60);
        $this->assertTrue($running->get());

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:108
            ->postJson("/api/projects/{$application->id}/git/push")
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/GitView.vue:1427
            ->assertJsonPath('message', EngineText::SAFE_REFUSAL);

        Http::assertNothingSent();
        $running->release();
    }

    public function test_a_connect_while_another_git_operation_of_the_project_runs_is_refused_as_busy(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake();
        $running = Cache::lock(GitService::operationLockKey($application->id), 60);
        $this->assertTrue($running->get());

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:533 (`Api.post('/instances/{id}/git/connect', buildConnectPayload())`; body Git.vue:1142-1148)
            ->postJson("/api/projects/{$application->id}/git/connect", [
                'repo_url' => 'https://github.com/octocat/Hello-World.git',
                'branch' => 'master',
            ])
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonPath('message', EngineText::SAFE_REFUSAL);

        Http::assertNothingSent();
        $running->release();
    }

    public function test_a_push_after_the_other_operation_ended_reaches_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/GitController.php:367 -> GitController::push
            'engine.example.com/api/projects/site1/git/push' => Http::response(['data' => ['nothing_to_push' => true]]),
            // The git log row reads the commit HEAD is at (GitOperationLog::commitAttributes).
            // Engine: core/app/Http/Controllers/User/GitController.php:162 -> GitController::commits
            'engine.example.com/api/projects/site1/git/commits*' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:108
            ->postJson("/api/projects/{$application->id}/git/push")
            ->assertOk();

        $this->assertTrue(Cache::lock(GitService::operationLockKey($application->id), 60)->get(), 'the push kept the lock');
    }
}
