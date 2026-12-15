<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * An uploaded archive name with spaces or quotes is stored under a path the redeploy accepts.
 */
final class ArchiveFileNameTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['details' => ['template' => 'dind']]),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (nothing runs)
        Http::fake(['engine.example.com/api/projects/*/deploys' => Http::response(['data' => []])]);

        return Application::query()->where('engine_username', 'site1')->firstOrFail();
    }

    public function test_a_redeploy_takes_the_path_the_upload_answered_for_a_browser_file_name(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $path = 'project/.panelalpha-upload/h22a space (1) é.zip';

        // Engine: core/app/Http/Controllers/UserController.php:750 -> UserController::rebuild
        Http::fake(['engine.example.com/api/projects/site1/rebuild' => Http::response(['data' => ['status' => 'queued']], 202)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
            ->postJson("/api/projects/{$application->id}/redeploy", ['remote_filepath' => $path])
            ->assertStatus(202);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/projects/site1/rebuild')
            && $request['zip_path'] === $path);
    }

    public function test_the_upload_refuses_a_name_the_multipart_file_name_cannot_carry(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        foreach (["h22a 'quote\".zip", "tab\tname.zip"] as $filename) {
            // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:7
            $this->actingAs($user)
                ->call('POST', "/api/projects/{$application->id}/deploy/upload?filename=".rawurlencode($filename), [], [], [], [
                    'CONTENT_TYPE' => 'application/octet-stream',
                    'HTTP_ACCEPT' => 'application/json',
                ], "PK\x03\x04zip")
                ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55 (errors group loop)
                ->assertJsonPath('errors.filename.0', 'The filename field format is invalid.');
        }

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/files/'));
    }

    public function test_a_redeploy_still_refuses_a_path_out_of_the_home_or_with_a_quote(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        foreach (['project/../../etc/x.zip', 'project/.panelalpha-upload/a"b.zip', 'project\\x.zip'] as $path) {
            $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
                ->postJson("/api/projects/{$application->id}/redeploy", ['remote_filepath' => $path])
                ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55 (errors group loop)
                ->assertJsonPath('errors.remote_filepath.0', 'The archive path is invalid.');
        }

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/rebuild'));
    }
}
