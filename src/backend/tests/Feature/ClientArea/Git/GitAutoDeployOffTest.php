<?php

namespace Tests\Feature\ClientArea\Git;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `PUT /projects/{id}/auto-deploy {auto_deploy_enabled: false}` removes only
 * the deploy hook the panel registered (`git_webhook_id`). With auto-deploy
 * off already, an Engine hook the owner made through the API or MCP and
 * entered at the git host by hand stays.
 */
class GitAutoDeployOffTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_switching_off_auto_deploy_that_is_off_keeps_a_hook_the_panel_did_not_register(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['git_repo' => 'https://github.com/acme/site', 'git_branch' => 'main']]);
        $application->forceFill(['git_token' => 'ghp_token', 'git_provider' => 'github', 'git_webhook_id' => null])->save();

        Http::fake([
            // Engine: core/app/Http/Controllers/User/GitController.php:86 -> GitController::status
            'engine.example.com/api/projects/site1/git/status' => Http::response(['data' => ['connected' => true, 'branch' => 'main', 'repository_exists' => true]]),
            // Engine: core/app/Http/Controllers/User/DeployHookController.php:158 -> DeployHookController::show, :223 -> DeployHookController::destroy
            'engine.example.com/api/projects/site1/git/deploy-hook' => fn ($request) => $request->method() === 'DELETE'
                ? Http::response(null, 204)
                // Engine: core/app/Http/Controllers/User/DeployHookController.php:189 -> DeployHookController::show, {data: the hook}
                : Http::response(['data' => [
                    'url' => 'https://engine.test/hooks/abc',
                    'path' => 'project',
                    'tls' => ['state' => 'valid', 'warning' => null],
                ]]),
            // External: https://docs.github.com/en/rest/repos/webhooks
            'api.github.com/*' => Http::response(null, 204),
        ]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:120
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/git/git.api.ts:121 (`data.data`)
            ->putJson("/api/projects/{$application->id}/auto-deploy", ['auto_deploy_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.auto_deploy_enabled', false)
            ->assertJsonPath('data.webhook_registered', false);

        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE' && str_contains($r->url(), '/git/deploy-hook'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'api.github.com'));
        $this->assertNull(Application::query()->findOrFail($application->id)->git_webhook_id);
    }
}
