<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Support\EngineText;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Try Again on a failed "Install WordPress" whose server went down while the
 * install ran: the panel's copy of the project was synced before the failure,
 * so the retry asks the Engine how the project stands before it re-runs.
 */
final class RetryInstallServerUnreachableTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** @var list<string> Engine calls by "METHOD /path" */
    private array $calls = [];

    public function test_a_retry_while_the_server_does_not_answer_is_refused_and_the_install_stays_failed(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->failedInstall($user, ['details' => ['deployed_before' => false]]);
        Http::fake(['engine.example.com/*' => fn () => throw new ConnectionException('Engine down')]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $response = $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install", [])
            // CA reads: src/frontend/client-area/src/entities/project/retry-install.ts:52-54 (the message as an alert)
            ->assertStatus(503);

        $this->assertSame(json_encode(['message' => EngineText::SAFE_UNAVAILABLE]), $response->getContent());
        Queue::assertNotPushed(InstallWordPressJob::class);
        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
    }

    public function test_a_retry_after_the_server_is_back_redeploys_a_failure_the_stored_copy_missed(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->failedInstall($user, ['details' => ['deployed_before' => false]]);
        $this->fakeEngine(['details' => [
            'deployment_status' => 'failed',
            'deployed_before' => false,
            'error' => 'The deploy stopped without finishing — the engine process running it is gone. This usually means the host restarted or ran out of memory. Deploy again to retry.',
        ]]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install", [])
            // CA reads: src/frontend/client-area/src/entities/project/retry-install.ts:51 (the instance, installing again)
            ->assertOk()->assertJsonPath('data.async_status.installation', 'in_progress');

        $this->assertContains('GET /api/projects/site1', $this->calls);
        $this->assertContains('POST /api/projects/site1/rebuild', $this->calls);
        Queue::assertPushed(InstallWordPressJob::class, 1);
        // The retry asked for gets its own runs after a server that does not answer.
        $this->assertArrayNotHasKey(InstallWordPressJob::SERVER_RETRIES, $application->fresh()?->wordpressInstall?->params ?? []);
    }

    /**
     * A classic project `site1` synced with `$project` and a failed "Install
     * WordPress".
     *
     * @param  array<string, mixed>  $project
     */
    private function failedInstall(User $user, array $project): Application
    {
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
                // The runs queued after a server that did not answer were all used.
                InstallWordPressJob::SERVER_RETRIES => count(InstallWordPressJob::SERVER_RETRY_DELAYS),
            ],
        ]);

        return $application->fresh() ?? $application;
    }

    /**
     * The Engine as it stands now: `$project` is the project it answers; it
     * records every call and accepts a rebuild.
     *
     * @param  array<string, mixed>  $project
     */
    private function fakeEngine(array $project): void
    {
        Http::fake(function (Request $request) use ($project) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $this->calls[] = $request->method().' '.$path;
            if ($request->method() === 'GET' && str_ends_with($path, '/projects/site1')) {
                // Engine: core/app/Http/Controllers/UserController.php:1034 -> show()
                return Http::response(['data' => $this->engineProject(10, 'site1', $project)]);
            }
            if ($request->method() === 'POST' && str_ends_with($path, '/rebuild')) {
                // Engine: core/app/Http/Controllers/UserController.php:757 -> rebuild (202, the deploy task)
                return Http::response(['data' => ['id' => 77, 'status' => 'queued']], 202);
            }
            if (str_ends_with($path, '/deploys')) {
                // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (the project's deploys, newest first)
                return Http::response(['data' => [['id' => 3, 'status' => 'failed', 'source' => 'template', 'task_id' => 41]]]);
            }
            if (str_contains($path, '/projects/all')) {
                // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
                return Http::response(['data' => [$this->engineProject(10, 'site1', $project)]]);
            }

            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (no task of the project runs)
            return Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]]);
        });
    }
}
