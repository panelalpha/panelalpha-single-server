<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\DeployService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A project that deploys from git refuses an archive upload and redeploy before any Engine call.
 */
class GitProjectArchiveTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_an_archive_upload_to_a_git_project_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->gitProject($user);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:7
            ->call('POST', "/api/projects/{$application->id}/deploy/upload?filename=site.zip", [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_ACCEPT' => 'application/json',
            ], 'PK-zip-bytes')
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55
            ->assertJsonValidationErrors(['filename' => DeployService::GIT_PROJECT_ARCHIVE]);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/files/') || str_contains($request->url(), '/tasks'));
    }

    public function test_a_redeploy_of_a_git_project_with_an_archive_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->gitProject($user);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16 (`remote_filepath`, `mode: fileMode`)
            ->postJson("/api/projects/{$application->id}/redeploy", [
                'remote_filepath' => 'project/.panelalpha-upload/site.zip',
                'mode' => 'replace',
            ])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55
            ->assertJsonValidationErrors(['remote_filepath' => DeployService::GIT_PROJECT_ARCHIVE]);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/git/') || str_contains($request->url(), '/rebuild'));
    }

    private function gitProject(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['details' => ['template' => 'dind', 'git_repo' => 'https://github.com/acme/site', 'git_branch' => 'main']]),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        return Application::query()->where('engine_username', 'site1')->firstOrFail();
    }
}
