<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Projects\ProjectReplaceMark;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Engine reports a restore `completed` before the panel's watcher ends
 * the project's replace mark (its next poll, then the site-host and WordPress
 * follow-up). The writes stay refused until then, so the backups list keeps
 * the restored row restoring until the mark ends, never `finished` beside a busy 409.
 */
class RestoreRowFollowsReplaceMarkTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const BACKUPS = 'engine.example.com/api/projects/site1/backups';

    /**
     * @return array<string, mixed>
     */
    private function engineBackup(int $id, string $restore): array
    {
        // Engine: core/app/Http/Resources/BackupResource.php:12 -> BackupResource::toArray
        return [
            'id' => $id,
            'username' => 'site1',
            'container_id' => 1,
            'kind' => 'manual',
            'note' => null,
            'contents' => ['files' => true, 'databases' => false],
            'async_status' => ['backup' => 'completed', 'restore' => $restore],
            'error' => null,
            'size_bytes' => 2048,
            'created_at' => '2026-10-1'.$id.'T12:00:00.000000Z',
            'updated_at' => '2026-10-1'.$id.'T12:00:00.000000Z',
            'items' => [
                // Engine: core/app/Http/Resources/BackupItemResource.php:12 -> BackupItemResource::toArray
                ['id' => 50 + $id, 'remote_path' => "backups/site1/{$id}/home.tar.gz", 'size_bytes' => 1024, 'details' => ['type' => 'files', 'name' => 'home']],
            ],
        ];
    }

    public function test_the_restored_row_reads_restoring_until_the_watcher_ends_the_mark(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show (the restore reads the backup's parts first)
            self::BACKUPS.'/4' => Http::response(['data' => $this->engineBackup(4, 'completed')]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:211 -> BackupController::restore (202)
            self::BACKUPS.'/4/restore' => Http::response(['data' => ['id' => 4, 'async_status' => ['backup' => 'completed', 'restore' => 'pending', 'task_id' => 8]]], 202),
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index (the restore task has ended; an older restore of 3 too)
            self::BACKUPS => Http::response(['data' => [$this->engineBackup(4, 'completed'), $this->engineBackup(3, 'completed')]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/backups/4/restore", [
            'restoreDirectory' => true,
            'restoreDatabase' => false,
            'deleteExistingFiles' => true,
        ])->assertOk();
        $this->assertTrue(ProjectReplaceMark::running($application->id));

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backups-list.ts:188 (`async_status`)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.id', 4)
            ->assertJsonPath('data.0.async_status.restore', 'in_progress')
            ->assertJsonPath('data.1.id', 3)
            ->assertJsonPath('data.1.async_status.restore', 'finished');

        (new WatchBackupTaskJob($application->id, 8, 4, 'restore', 'user.instance.backup.restore_finished', 'user.instance.backup.restore_failed'))->failed();
        $this->assertFalse(ProjectReplaceMark::running($application->id));

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backups-list.ts:188 (`async_status`)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.async_status.restore', 'finished');
    }

    public function test_a_push_mark_changes_no_backup_row(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
            self::BACKUPS => Http::response(['data' => [$this->engineBackup(4, 'completed')]]),
        ]);
        ProjectReplaceMark::start($application->id);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backups-list.ts:188 (`async_status`)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.async_status.restore', 'finished');
    }
}
