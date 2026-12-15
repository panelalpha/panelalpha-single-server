<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\OnboardingDeployService;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The same git create sent several times at once (a double click, or a script
 * firing the request in parallel) must create one project, not one per
 * request: the create holds a per-service lock, and a request that finds it
 * taken is refused before any Engine call.
 */
class ParallelGitCreateTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'service_id' => VirtualService::ID,
            'source_type' => 'git',
            'repo_url' => 'https://github.com/example/site.git',
            'branch' => 'main',
        ];
    }

    private function fakeEngine(): void
    {
        $this->configureEngine();
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)]]);
        $this->fakeEngineDeploys('sitepar');

        Queue::fake();
        // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
        Http::fake([
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 58,
                'username' => 'sitepar',
                'details' => ['username' => 'sitepar', 'domain' => 'sitepar.panelalpha.online', 'action' => 'deploy'],
            ]], 202),
        ]);
    }

    public function test_a_git_create_while_another_create_of_the_service_runs_is_refused_without_an_engine_call(): void
    {
        $this->fakeEngine();
        $user = User::factory()->create();

        $lock = Cache::lock(OnboardingDeployService::createLockKey($user, VirtualService::ID), 30);
        $this->assertTrue($lock->get());

        try {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
            $this->actingAs($user)
                ->postJson('/api/projects/deploy', $this->payload())
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:519
                ->assertJsonValidationErrors('service_id');

            Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects'));
            $this->assertSame(0, Application::query()->count());
        } finally {
            $lock->release();
        }

        // The held lock was the only reason: once the first create ended, the
        // next one goes through and creates the project.
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        $this->actingAs($user)->postJson('/api/projects/deploy', $this->payload())->assertOk();
        $this->assertSame(1, Application::query()->count());
    }

    public function test_the_create_releases_its_lock_when_it_ends(): void
    {
        $this->fakeEngine();
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        $this->actingAs($user)->postJson('/api/projects/deploy', $this->payload())->assertOk();

        $lock = Cache::lock(OnboardingDeployService::createLockKey($user, VirtualService::ID), 30);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_the_lock_is_per_user(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->assertNotSame(
            OnboardingDeployService::createLockKey($first, VirtualService::ID),
            OnboardingDeployService::createLockKey($second, VirtualService::ID),
        );
    }
}
