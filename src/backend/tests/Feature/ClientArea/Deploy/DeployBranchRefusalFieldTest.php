<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The Engine's refusal of a branch the repository lacks names `branch`, the field this endpoint takes,
 * not the Engine's `git_branch`.
 */
class DeployBranchRefusalFieldTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_branch_the_repository_lacks_is_refused_on_the_branch_field(): void
    {
        $this->configureEngine();
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)]]);
        Queue::fake();
        $message = "github.com has no branch or tag named 'no-such-branch'. The default branch is 'master'; omit `git_branch` to use it.";
        // Engine: core/app/Lib/Deploy/Source/GitRemoteProbe.php:589-597 -> branchProblem (422, field git_branch, code git_branch_not_found)
        Http::fake([
            'engine.example.com/api/projects' => Http::response([
                'message' => $message,
                'errors' => ['git_branch' => [$message]],
                'problems' => [['field' => 'git_branch', 'code' => 'git_branch_not_found', 'message' => $message]],
            ], 422),
        ]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        $response = $this->actingAs($user)->postJson('/api/projects/deploy', [
            'service_id' => VirtualService::ID,
            'source_type' => 'git',
            'repo_url' => 'https://github.com/example/site.git',
            'branch' => 'no-such-branch',
        ]);

        $response->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:519
            ->assertJsonValidationErrors('branch')
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
            ->assertJsonMissingValidationErrors('git_branch');
        $this->assertStringContainsString('omit `branch` to use it', (string) $response->json('errors.branch.0'));
        $this->assertStringNotContainsString('git_branch', (string) $response->getContent());
        $this->assertSame(0, Application::query()->count());
    }
}
