<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\ClientArea\Jobs\Application\WatchDeployJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Provisioning\ProvisionRequest;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * An Engine restart cut a project's first deploy before any sync described the project: the Engine closed the deploy
 * with "Deploy again to retry", and the redeploy or retry it asks for answered "A deploy of this project is already
 * running." until the next sync. The deploy has ended and no task runs, so the row is mirrored and the retry goes on.
 */
final class RetryAfterInterruptedFirstDeployTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string INTERRUPTED = 'The deploy stopped without finishing — the engine process running it is gone. This usually means the host restarted or ran out of memory. Deploy again to retry.';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->configureEngine();
    }

    private function createdProject(User $user): Application
    {
        // Engine: core/app/Http/Controllers/UserController.php:300 -> UserController::storeAsync
        Http::fake(['engine.example.com/api/projects' => Http::response(['data' => [
            'id' => 55,
            'username' => 'shop',
            'status' => 'queued',
        ]], 202)]);
        $application = $this->app->make(ApplicationProvisioner::class)
            ->provision($user, new ProvisionRequest(domain: 'shop.example.com'))
            ->application;
        $this->assertSame('pending', $application->status);
        $this->assertFalse($application->isMirrored());

        return $application;
    }

    /**
     * @param  array<string, mixed>  $deploy
     */
    private function fakeEngine(array $deploy, int $activeTasks = 0): void
    {
        $details = ['template' => 'dind', 'git_repo' => 'https://github.com/acme/shop', 'git_branch' => 'main', 'deployment_status' => 'failed', 'error' => self::INTERRUPTED];
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:61 -> index
            'engine.example.com/api/projects/shop/deploys' => Http::response(['data' => [$deploy]]),
            // Engine: core/app/Http/Controllers/TaskController.php:119 -> index
            'engine.example.com/api/tasks*' => Http::response([
                'data' => $activeTasks > 0 ? [['id' => 9, 'status' => 'running', 'username' => 'shop']] : [],
                'meta' => ['last_page' => 1, 'total' => $activeTasks],
            ]),
            // Engine: core/app/Http/Controllers/UserController.php:1176 -> show
            'engine.example.com/api/projects/shop' => Http::response(['data' => $this->engineProject(10, 'shop', ['details' => $details])]),
            // Engine: core/app/Http/Controllers/User/GitController.php:379 -> pull
            'engine.example.com/api/projects/shop/git/pull' => Http::response(['data' => ['status' => 'queued']], 202),
        ]);
    }

    /** @return array<string, mixed> */
    private function interruptedDeploy(): array
    {
        return $this->engineDeploy(['status' => 'failed', 'kind' => 'install', 'error' => self::INTERRUPTED, 'action' => null]);
    }

    public function test_a_redeploy_after_an_interrupted_first_deploy_is_accepted(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->createdProject($user);
        $this->fakeEngine($this->interruptedDeploy());

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
            ->postJson("/api/projects/{$application->id}/redeploy", ['branch' => 'main'])
            ->assertStatus(202);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/projects/shop/git/pull'));
        Queue::assertPushed(WatchDeployJob::class, static fn (WatchDeployJob $job): bool => $job->applicationId === $application->id);
        $this->assertTrue($application->refresh()->isMirrored());
        $this->assertNotSame('pending', $application->status);
    }

    public function test_a_retry_after_an_interrupted_first_deploy_is_accepted(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->createdProject($user);
        $this->fakeEngine($this->interruptedDeploy());

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
            ->putJson("/api/projects/{$application->id}/retry-install")
            ->assertOk()
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:595
            ->assertJsonPath('data.async_status.installation', 'in_progress');

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/projects/shop/git/pull'));
        Queue::assertPushed(WatchDeployJob::class, static fn (WatchDeployJob $job): bool => $job->applicationId === $application->id
            && $job->finishedType === 'user.instance.installation_finished');
    }

    public function test_a_first_deploy_still_running_keeps_the_running_deploy_409(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->createdProject($user);
        $this->fakeEngine($this->engineDeploy(['status' => 'running', 'kind' => 'install', 'finished_at' => null]));

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
            ->postJson("/api/projects/{$application->id}/redeploy", ['branch' => 'main'])
            ->assertStatus(409)
        // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55
            ->assertJsonPath('message', 'A deploy of this project is already running.');

        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/projects/shop/'));
        $this->assertFalse($application->refresh()->isMirrored());
    }

    public function test_a_create_task_still_running_keeps_the_running_deploy_409(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->createdProject($user);
        $this->fakeEngine($this->interruptedDeploy(), activeTasks: 1);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
            ->postJson("/api/projects/{$application->id}/redeploy", ['branch' => 'main'])
            ->assertStatus(409)
        // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55
            ->assertJsonPath('message', 'A deploy of this project is already running.');

        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/projects/shop/'));
        $this->assertFalse($application->refresh()->isMirrored());
    }
}
