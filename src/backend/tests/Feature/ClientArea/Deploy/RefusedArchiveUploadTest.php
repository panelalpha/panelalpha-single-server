<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * An archive the upload refused is not deployed under the path the client
 * asked for: whatever still sits there (an earlier upload of the same name)
 * is not the archive the client last sent.
 */
class RefusedArchiveUploadTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string ARCHIVE = 'project/.panelalpha-upload/site.zip';

    private const string REFUSED = 'The last upload of this archive was refused. Upload a valid archive, then deploy it.';

    public function test_the_onboarding_deploy_refuses_the_path_of_a_refused_upload(): void
    {
        $user = User::factory()->create();
        $application = $this->onboardingApplication($user);
        Queue::fake();
        $this->fakeOnboardingEngine();

        $this->uploadOnboarding($user, $application, '<html>not a zip</html>')->assertStatus(422);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
        $this->actingAs($user)
            ->postJson('/api/projects/deploy', [
                'service_id' => VirtualService::ID,
                'domain_id' => $application->id,
                'source_type' => 'files',
                'remote_filepath' => [self::ARCHIVE],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.remote_filepath.0', self::REFUSED);

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/deploy-archive'));
    }

    public function test_an_accepted_upload_of_the_same_name_deploys_again(): void
    {
        $user = User::factory()->create();
        $application = $this->onboardingApplication($user);
        Queue::fake();
        $this->fakeOnboardingEngine();

        $this->uploadOnboarding($user, $application, '<html>not a zip</html>')->assertStatus(422);
        $this->uploadOnboarding($user, $application, "PK\x03\x04ZIP-BYTES")->assertOk();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153
        $this->actingAs($user)
            ->postJson('/api/projects/deploy', [
                'service_id' => VirtualService::ID,
                'domain_id' => $application->id,
                'source_type' => 'files',
                'remote_filepath' => [self::ARCHIVE],
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $application->id);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/deploy-archive') && $request['zip_path'] === self::ARCHIVE);
    }

    public function test_the_redeploy_refuses_the_path_of_a_refused_upload(): void
    {
        $user = User::factory()->create();
        Queue::fake();
        // Engine: core/app/Http/Controllers/UserController.php:750 -> UserController::rebuild
        Http::fake(['engine.example.com/api/projects/site1/rebuild' => Http::response(['data' => ['id' => 9]], 202)]);
        $application = $this->filesProject($user);

        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:7
        $this->actingAs($user)
            ->call('POST', "/api/projects/{$application->id}/deploy/upload?filename=site.zip", [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_ACCEPT' => 'application/json',
            ], '<html>not a zip</html>')
            ->assertStatus(422);

        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
        // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55 (errors group loop)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/redeploy", ['remote_filepath' => self::ARCHIVE])
            ->assertStatus(422)
            ->assertJsonPath('errors.remote_filepath.0', self::REFUSED);

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/rebuild'));
    }

    public function test_an_upload_refused_because_a_deploy_runs_leaves_the_staged_archive_deployable(): void
    {
        $user = User::factory()->create();
        Queue::fake();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $running = true;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
            'engine.example.com/api/projects/*/deploys' => function () use (&$running) {
                return Http::response(['data' => [$this->engineDeploy(['source' => 'archive', 'status' => $running ? 'running' : 'success'])]]);
            },
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index
            'engine.example.com/api/tasks*' => Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]]),
            // Engine: core/app/Http/Controllers/UserController.php:750 -> UserController::rebuild
            'engine.example.com/api/projects/site1/rebuild' => Http::response(['data' => ['id' => 9]], 202),
        ]);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:7
        $this->actingAs($user)
            ->call('POST', "/api/projects/{$application->id}/deploy/upload?filename=site.zip", [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_ACCEPT' => 'application/json',
            ], "PK\x03\x04ZIP-BYTES")
            ->assertConflict();

        $running = false;
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/redeploy", ['remote_filepath' => self::ARCHIVE])
            ->assertSuccessful();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/rebuild'));
    }

    /** A DinD project in files onboarding, as the domain step leaves it. */
    private function onboardingApplication(User $user): Application
    {
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $application->forceFill(['onboarding_files_at' => now()])->save();

        return $application;
    }

    /** A deployed files project with nothing running. */
    private function filesProject(User $user): Application
    {
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
        Http::fake(['engine.example.com/api/projects/*/deploys' => Http::response(['data' => []])]);
        // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index
        Http::fake(['engine.example.com/api/tasks*' => Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]])]);
        Http::fake();

        return $application;
    }

    private function fakeOnboardingEngine(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:149 -> files/mkdir
            'engine.example.com/api/projects/site1/files/mkdir' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:665 -> files/upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => true, 'path' => '/'.self::ARCHIVE]),
            // Engine: core/app/Http/Controllers/UserController.php:931 -> deploy-archive
            'engine.example.com/api/projects/site1/deploy-archive' => Http::response(['data' => ['id' => 7]], 202),
        ]);
    }

    private function uploadOnboarding(User $user, Application $application, string $body): TestResponse
    {
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:492
        return $this->actingAs($user)
            ->call(
                'POST',
                '/api/projects/upload-files?service_id='.VirtualService::ID."&domain_id={$application->id}&filename=site.zip",
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/zip', 'HTTP_ACCEPT' => 'application/json'],
                $body,
            );
    }
}
