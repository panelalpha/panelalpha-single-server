<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The git create answers the branch it deploys: the Engine's create answer has
 * no branch yet (a later sync brings it).
 */
class GitCreateBranchAnswerTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_the_create_answer_names_the_branch_the_deploy_was_asked_for(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)]]);
        $this->fakeEngineDeploys('spoon1');

        Queue::fake();
        // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
        Http::fake([
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 57,
                'username' => 'spoon1',
                'details' => ['username' => 'spoon1', 'domain' => 'spoon1.panelalpha.online', 'action' => 'deploy'],
            ]], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        $this->actingAs($user)->postJson('/api/projects/deploy', [
            'service_id' => VirtualService::ID,
            'source_type' => 'git',
            'repo_url' => 'https://github.com/octocat/Spoon-Knife.git',
            'branch' => 'main',
            'env_vars' => [],
        ])
            ->assertOk()
            ->assertJsonPath('data.source.branch', 'main')
            ->assertJsonPath('data.git_repository.branch', 'main');
    }
}
