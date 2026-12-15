<?php

namespace Tests\Feature\Legacy\SingleServer;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's single-server delete tests, on fixtures and Engine fakes.
 */
class ProjectDeleteTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_delete_wordpress_project(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(null, 204)]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
        $response = $this->actingAs($user)->deleteJson("/api/projects/{$application->id}", [
            'remove_data' => true,
            'remove_database' => true,
            'confirm' => true,
        ]);

        $response->assertStatus(200);
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/projects/site1'));
    }

    public function test_delete_wordpress_staging(): void
    {
        $user = User::factory()->create();
        $parent = $this->syncedApplication($user, 'site1');
        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'active',
            'type' => Application::TYPE_WORDPRESS,
            'staging_of_id' => $parent->id,
        ]);

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1-staging' => Http::response(null, 204)]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
        $response = $this->actingAs($user)->deleteJson("/api/projects/{$staging->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true]);

        $response->assertStatus(200);
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/projects/site1-staging'));
    }

    public function test_delete_wordpress_backup(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $backupId = 5;

        // The Engine delete task is watched by a queued job; sync in phpunit.xml.
        Queue::fake();
        // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
        // Engine: core/app/Http/Controllers/User/BackupController.php:268 -> BackupController::destroy (202)
        Http::fake([
            'engine.example.com/api/projects/site1/backups/'.$backupId => function ($request) use ($backupId) {
                if ($request->method() === 'DELETE') {
                    // Engine: core/app/Http/Controllers/User/BackupController.php:268 -> BackupController::destroy (202)
                    return Http::response(['data' => $this->engineBackup($backupId, [
                        'async_status' => ['delete' => 'pending', 'task_id' => 9],
                    ])], 202);
                }

                // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
                return Http::response(['data' => $this->engineBackup($backupId)]);
            },
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148
        $response = $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/wordpress/backups/{$backupId}");

        $response->assertStatus(200);
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/projects/site1/backups/'.$backupId));
    }

    /**
     * One `GET backups` row (Engine `BackupResource`), shared by the show and
     * delete stubs (BackupTest.php:52).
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
