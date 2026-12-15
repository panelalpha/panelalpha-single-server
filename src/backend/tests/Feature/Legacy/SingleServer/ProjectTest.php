<?php

namespace Tests\Feature\Legacy\SingleServer;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's single-server project tests, on fixtures and Engine fakes.
 *
 * The WordPress install and the classic staging answer 201 as in 1.x. The
 * install's Engine calls run in the queued install job (InstallWordPressTest),
 * so the request adds none after the domain step.
 */
class ProjectTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_create_wordpress_project(): void
    {
        $user = User::factory()->create();
        \Illuminate\Support\Facades\Queue::fake();

        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll; :300 -> projects storeAsync
        Http::fake([
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'test-wordpress-project']], 202),
        ]);
        $domainName = 'test-wordpress-project.example.com';

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        $response = $this->actingAs($user)->postJson('/api/services/'.VirtualService::ID.'/domains', [
            'domain' => $domainName,
        ]);
        $domainId = $response->json('data.id');
        assert(is_int($domainId));

        // The domain step's Engine calls; the install adds none.
        $sentBeforeInstall = count(Http::recorded());

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (Api.post('/instances/install', …))
        $response = $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $domainId,
        ]);

        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
        $response->assertStatus(201)->assertJsonPath('data.id', $domainId)->assertJsonPath('data.async_status.installation', 'in_progress');
        \Illuminate\Support\Facades\Queue::assertPushed(\PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob::class);
        $this->assertCount($sentBeforeInstall, Http::recorded());
    }

    public function test_create_wordpress_staging(): void
    {
        $user = User::factory()->create();
        $project = $this->syncedApplication($user, 'site1');
        $project->update(['type' => Application::TYPE_WORDPRESS]);

        // The copy is followed by a queued watcher.
        Queue::fake();
        // Engine: core/app/Http/Controllers/User/StagingController.php:58 -> StagingController::staging
        Http::fake(['engine.example.com/api/projects/site1/staging' => Http::response(['data' => [
            'id' => 50,
            'username' => 'site1-staging',
            'name' => '(staging) Site1',
            'domain' => 'staging.'.$project->domain,
            'status' => 'pending',
            'staging_of' => 'site1',
            'staging' => null,
            'details' => ['async_status' => ['staging' => 'in_progress']],
            'config' => [],
            'created_at' => '2026-10-10T00:00:00.000000Z',
        ], 'task_id' => 7], 202)]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:160
        $response = $this->actingAs($user)->postJson("/api/projects/{$project->id}/staging", [
            'domain' => 'staging.'.$project->domain,
        ]);

        $response->assertStatus(201);
        $staging = $response->json('data');
        $this->assertIsArray($staging);
        $this->assertSame(1, Application::query()->where('staging_of_id', $project->id)->count());
    }

    public function test_create_wordpress_backup(): void
    {
        $user = User::factory()->create();
        $project = $this->syncedApplication($user, 'site1');
        $project->update(['type' => Application::TYPE_WORDPRESS]);

        // The Engine copy task is watched by a queued job; sync in phpunit.xml.
        Queue::fake();
        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [
                ['id' => 3, 'name' => 'local', 'driver' => 'local', 'location' => '/var/backups', 'has_credentials' => false],
            ]]),
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => $this->engineBackup(5, [
                'async_status' => ['backup' => 'pending', 'source' => 'api', 'task_id' => 7],
            ])], 202),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $response = $this->actingAs($user)->postJson("/api/projects/{$project->id}/wordpress/backups", [
            'backupDirectory' => true,
            'backupDatabase' => false,
        ]);

        $response->assertStatus(200);
        $this->assertIsArray($response->json('data'));
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/projects/site1/backups')
            && $request['files'] === true
            && $request['databases'] === false);
    }

    /**
     * One `GET backups` row (Engine `BackupResource`), shared by the create and
     * delete assertions (BackupTest.php:52).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function engineBackup(int $id = 5, array $overrides = []): array
    {
        // Engine: core/app/Http/Resources/BackupResource.php:12 -> BackupResource::toArray
        return array_merge([
            'id' => $id,
            'username' => 'site1',
            'container_id' => 1,
            'kind' => 'manual',
            'note' => 'Before update',
            'contents' => ['files' => true, 'databases' => true],
            'async_status' => ['backup' => 'completed', 'source' => 'api'],
            'error' => null,
            'size_bytes' => 2048,
            'created_at' => '2026-10-10T12:00:00.000000Z',
            'updated_at' => '2026-10-10T12:05:00.000000Z',
            'items' => [],
        ], $overrides);
    }
}
