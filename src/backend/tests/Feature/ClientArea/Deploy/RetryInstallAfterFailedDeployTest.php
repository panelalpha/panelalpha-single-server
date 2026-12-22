<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * When a host reboot cut the Engine's first deploy of a classic project,
 * `PUT /projects/{id}/retry-install` runs the Engine deploy again before the install.
 */
final class RetryInstallAfterFailedDeployTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** @var list<string> Engine calls by "METHOD /path" */
    private array $calls = [];

    public function test_retry_redeploys_a_project_whose_first_engine_deploy_failed_then_reruns_the_install(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->failedInstall($user, [
            'deployment_status' => 'failed',
            'deployed_before' => false,
            'error' => 'The deploy stopped without finishing — the engine process running it is gone. This usually means the host restarted or ran out of memory. Deploy again to retry.',
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $retry = $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install", []);

        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:571 (the instance, installing again)
        $retry->assertOk()->assertJsonPath('data.async_status.installation', 'in_progress');
        $this->assertContains('POST /api/projects/site1/rebuild', $this->calls);
        Queue::assertPushed(InstallWordPressJob::class, 1);
        $this->assertSame(WordPressInstall::IN_PROGRESS, $application->fresh()?->wordpressInstall?->status);
    }

    /**
     * The Engine may close the deploy as failed in its log only, so the project
     * keeps no outcome and only `app.status` says `failed`.
     */
    public function test_retry_redeploys_a_project_whose_first_deploy_the_engine_closed_in_its_log_only(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->failedInstall($user, [], 'failed');
        $application->wordpressInstall?->update(['error' => 'The deploy stopped without finishing — the engine process running it is gone. This usually means the host restarted or ran out of memory. Deploy again to retry.']);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $retry = $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install", []);

        // CA reads: src/frontend/client-area/src/entities/project/retry-install.ts:51 (the instance, installing again)
        $retry->assertOk()->assertJsonPath('data.async_status.installation', 'in_progress');
        $this->assertContains('POST /api/projects/site1/rebuild', $this->calls);
        Queue::assertPushed(InstallWordPressJob::class, 1);
    }

    /**
     * A create that failed before the account existed (a full disk) leaves the
     * project without an outcome or an error: only its task failed.
     */
    public function test_retry_redeploys_a_project_whose_create_only_its_task_records_as_failed(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (newest first)
        Http::fake(['engine.example.com/api/tasks*' => Http::response(['data' => [
            ['id' => 8, 'job_type' => 'App\\Jobs\\DeployProject', 'status' => 'failed', 'username' => 'site1', 'details' => ['action' => 'deploy']],
        ], 'meta' => ['last_page' => 1, 'total' => 1]])]);
        $application = $this->failedInstall($user, [], 'none');

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install", [])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:571 (the instance, installing again)
            ->assertJsonPath('data.display_status', 'pending');

        $this->assertContains('POST /api/projects/site1/rebuild', $this->calls);
        Queue::assertPushed(InstallWordPressJob::class, 1);
    }

    public function test_retry_of_an_install_on_a_deployed_project_does_not_redeploy(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->failedInstall($user, ['deployment_status' => 'success']);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install", [])->assertOk();

        $this->assertNotContains('POST /api/projects/site1/rebuild', $this->calls);
        Queue::assertPushed(InstallWordPressJob::class, 1);
    }

    public function test_an_install_that_is_not_failed_is_refused_without_a_redeploy(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->failedInstall($user, ['deployment_status' => 'failed', 'deployed_before' => false]);
        $application->wordpressInstall?->update(['status' => WordPressInstall::IN_PROGRESS]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install", [])
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43 (key 0 shows the message alone)
            ->assertStatus(422)->assertJsonPath('errors.0.0', 'Cannot retry installation on this instance.');

        $this->assertNotContains('POST /api/projects/site1/rebuild', $this->calls);
        Queue::assertNotPushed(InstallWordPressJob::class);
    }

    /**
     * A classic project `site1` with the Engine `details` given and a failed
     * "Install WordPress"; the Engine records every call and accepts a rebuild.
     *
     * @param  array<string, mixed>  $details
     * @param  string|null  $app  the Engine's `app.status`
     */
    private function failedInstall(User $user, array $details, ?string $app = null): Application
    {
        $project = ['details' => $details] + ($app === null ? [] : ['app' => ['status' => $app]]);
        $application = $this->syncedApplication($user, 'site1', $project);
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::FAILED,
            'error' => 'boom',
            'params' => [
                'url' => 'https://site1.example.com',
                'title' => 'My blog',
                'admin_user' => 'admin',
                'admin_email' => 'owner@example.com',
                'admin_password' => 'Secret-pass-1',
                'locale' => null,
                'version' => null,
                'dir' => '',
                'db_prefix' => 'wp_',
                'theme' => null,
            ],
        ]);

        Http::fake(function (Request $request) use ($details, $project) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $this->calls[] = $request->method().' '.$path;
            if ($request->method() === 'POST' && str_ends_with($path, '/rebuild')) {
                // Engine: core/app/Http/Controllers/UserController.php:757 -> rebuild (202, the deploy task)
                return Http::response(['data' => ['id' => 77, 'status' => 'queued']], 202);
            }
            if (str_ends_with($path, '/deploys')) {
                // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (the project's deploys, newest first)
                return Http::response(['data' => [['id' => 3, 'status' => $details['deployment_status'] ?? (isset($project['app']) ? $project['app']['status'] : 'success'), 'source' => 'template', 'task_id' => 41]]]);
            }
            if (str_contains($path, '/projects/all')) {
                // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
                return Http::response(['data' => [$this->engineProject(10, 'site1', $project)]]);
            }

            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (no task of the project runs)
            return Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]]);
        });

        return $application->fresh() ?? $application;
    }
}
