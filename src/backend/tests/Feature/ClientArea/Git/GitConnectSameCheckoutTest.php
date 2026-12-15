<?php

namespace Tests\Feature\ClientArea\Git;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Hosting\HostGuard;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A connect that names the repository and branch the project already follows
 * changes nothing in its checkout, so the panel's record of the deployed
 * commit stays: without it `GET /git/commits` starts from nothing and the
 * Redeploy dialog lists the whole history as new commits.
 */
class GitConnectSameCheckoutTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app->instance(HostGuard::class, new class implements HostGuard
        {
            public function assertAllowed(string $host): void
            {
                if (! $this->allows($host)) {
                    throw ValidationException::withMessages(['host' => ['blocked']]);
                }
            }

            public function allows(string $host): bool
            {
                return $host !== TestNetwork::private(5);
            }

            public function validatedAddresses(string $host): array
            {
                return [$host];
            }
        });
    }

    public function test_a_connect_to_the_repository_and_branch_already_followed_keeps_the_deployed_commit(): void
    {
        $user = User::factory()->create();
        $application = $this->deployedProject($user);

        // Engine: core/app/Http/Controllers/User/GitController.php:181 -> GitController::connect (+status :246, deploy-hook GET DeployHookController.php:158 -> DeployHookController::show (DeployHookActions.php:54-68))
        Http::fake([
            'engine.example.com/api/projects/site1/git/connect' => Http::response(['data' => ['connected' => true]]),
            'engine.example.com/api/projects/site1/git/status' => Http::response(['data' => ['connected' => true, 'branch' => 'main']]),
            'engine.example.com/api/projects/site1/git/deploy-hook' => Http::response(['data' => []]),
        ]);

        // The same repository typed with `.git`, no branch: the project's own.
        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:533 (`Api.post('/instances/{id}/git/connect', buildConnectPayload())`; body Git.vue:1142-1148)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:533 (`response.data.data`; the CA refetches the status)
            ->postJson("/api/projects/{$application->id}/git/connect", ['repo_url' => 'https://github.com/acme/site.git'])
            ->assertOk()
            ->assertJsonPath('data.last_deployed_commit_hash', str_repeat('a', 40))
            ->assertJsonPath('data.last_deployed_commit_message', 'Deployed');

        $fresh = $application->fresh();
        $this->assertSame(str_repeat('a', 40), $fresh?->git_last_commit_hash);
        $this->assertNotNull($fresh?->git_last_commit_at);

        // Another branch is another checkout: its deploy record starts over.
        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:533 (`Api.post('/instances/{id}/git/connect', buildConnectPayload())`; body Git.vue:1142-1148)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:533 (`response.data.data`; the CA refetches the status)
            ->postJson("/api/projects/{$application->id}/git/connect", ['repo_url' => 'https://github.com/acme/site', 'branch' => 'develop'])
            ->assertOk();

        $this->assertNull($application->fresh()?->git_last_commit_hash);
    }

    private function deployedProject(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['details' => ['git_repo' => 'https://github.com/acme/site', 'git_branch' => 'main']]),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        // CA reads: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (`response.data.data`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'site1')->firstOrFail();
        $application->forceFill([
            'git_source' => 'https://github.com/acme/site',
            'git_last_commit_hash' => str_repeat('a', 40),
            'git_last_commit_message' => 'Deployed',
            'git_last_commit_at' => now(),
        ])->save();

        return $application;
    }
}
