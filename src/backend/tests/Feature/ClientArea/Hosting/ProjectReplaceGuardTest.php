<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Jobs\Application\WatchPushJob;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Projects\ProjectReplaceMark;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * While a backup restore or a staging push replaces a project, the Engine
 * refuses another backup, staging or delete call with its busy 409, but not
 * the file manager or the WordPress tools. The panel marks the project from the
 * restore (or push) request until its watcher ends, and those writes answer the
 * same busy 409 meanwhile.
 *
 * Also: "Restore Latest Backup" answers the restore it queued, not the
 * previous restore's `finished`.
 *
 * Engine: core/app/Http/Controllers/User/BackupController.php.
 */
class ProjectReplaceGuardTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const BACKUPS = 'engine.example.com/api/projects/site1/backups';

    private function application(User $user): Application
    {
        return $this->syncedApplication($user, 'site1');
    }

    private function fakeRestore(int $status = 202): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show (the restore reads the backup's parts first)
            self::BACKUPS.'/4' => Http::response(['data' => [
                'id' => 4,
                'username' => 'site1',
                'kind' => 'manual',
                'contents' => ['files' => true, 'databases' => true],
                'async_status' => ['backup' => 'completed'],
                'items' => [
                    // Engine: core/app/Http/Resources/BackupItemResource.php:12 -> BackupItemResource::toArray
                    ['id' => 9, 'details' => ['type' => 'files', 'name' => 'home', 'scope' => 'home']],
                    ['id' => 10, 'details' => ['type' => 'database', 'name' => 'site1_wp']],
                ],
            ]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index (an earlier restore finished)
            self::BACKUPS => Http::response(['data' => [$this->engineBackup()]]),
            self::BACKUPS.'/*/restore' => $status === 202
                // Engine: core/app/Http/Controllers/User/BackupController.php:211 -> BackupController::restore (202)
                ? Http::response(['data' => ['id' => 4, 'async_status' => ['backup' => 'completed', 'restore' => 'pending', 'task_id' => 8]]], 202)
                // Engine: core/app/Http/Controllers/User/BackupController.php:211 -> BackupController::restore (the busy 409)
                : Http::response(['message' => 'The project is busy with another operation.'], $status),
        ]);
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function restore(User $user, Application $application): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        return $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/backups/4/restore", [
            'restoreDirectory' => true,
            'restoreDatabase' => true,
            'deleteExistingFiles' => true,
        ]);
    }

    public function test_a_restore_refuses_file_manager_and_wordpress_writes_until_it_ends(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $this->fakeRestore();

        $this->restore($user, $application)->assertOk();
        $this->assertTrue(ProjectReplaceMark::running($application->id));

        // CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
        $this->actingAs($user)
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => 'lost.txt'])
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/hosting/file-manager/fm-open.ts:48
            ->assertJsonPath('message', EngineText::SAFE_REFUSAL);
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:27
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/users", ['username' => 'huntg', 'email' => 'g@example.com', 'password' => 'Secret-pass-1', 'role' => 'administrator'])
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/AppPasswordsModal.vue:230 (`message`)
            ->assertJsonPath('message', EngineText::SAFE_REFUSAL);
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76 (`PUT plugins/{name}/activate`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/akismet/activate")
            ->assertStatus(409);
        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73 (`POST themes/new/{slug}/install`, no body)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/themes/new/twentytwenty/install")
            ->assertStatus(409);

        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/files/')
            || str_contains($request->url(), '/wp/'));

        // The restore's watcher ends the mark, however it ends.
        (new WatchBackupTaskJob($application->id, 8, 4, 'restore', 'user.instance.backup.restore_finished', 'user.instance.backup.restore_failed'))->failed();
        $this->assertFalse(ProjectReplaceMark::running($application->id));
    }

    public function test_a_refused_restore_leaves_the_project_writable(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        $this->fakeRestore(409);

        $this->restore($user, $application)->assertStatus(409);

        $this->assertFalse(ProjectReplaceMark::running($application->id));
    }

    /**
     * A restore the Engine refuses while a push replaces the project leaves the
     * push's mark in place.
     */
    public function test_a_refused_restore_during_a_push_keeps_the_project_locked(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        // The push to this project runs: its request set the mark.
        $this->assertTrue(ProjectReplaceMark::start($application->id));
        $this->fakeRestore(409);

        $this->restore($user, $application)->assertStatus(409);

        $this->assertTrue(ProjectReplaceMark::running($application->id));
        // CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:121
        $this->actingAs($user)
            ->postJson("/api/file-manager/create-file/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'name' => 'lost.txt'])
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/hosting/file-manager/fm-open.ts:48
            ->assertJsonPath('message', EngineText::SAFE_REFUSAL);
        // A second start does not own the mark.
        $this->assertFalse(ProjectReplaceMark::start($application->id));
    }

    /**
     * The Engine does not know about the panel's WordPress jobs, so the panel refuses the restore with the busy
     * 409 while one is queued or running.
     */
    public function test_a_restore_is_refused_while_a_plugin_install_runs(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        $this->fakeRestore();
        // A plugin install the CA queued (`POST plugins/new/{slug}/install`), still pending.
        WordPressAsyncStatus::query()->create([
            'application_id' => $application->id,
            'type' => WordPressAsyncStatus::PLUGIN,
            'name' => 'akismet',
            'action' => 'install',
            'status' => WordPressAsyncStatus::PENDING,
        ]);

        $this->restore($user, $application)
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166
            ->assertJsonPath('message', EngineText::SAFE_REFUSAL);

        Http::assertNotSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/restore'));
        $this->assertFalse(ProjectReplaceMark::running($application->id));

        // "Restore Latest Backup" goes through the same restore, on the backups fakeRestore() lists.
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route: the old CA sent the latest backup's flags here)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 5])
            ->assertStatus(409);
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/restore'));
    }

    public function test_a_finished_or_abandoned_wordpress_operation_does_not_block_a_restore(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        $this->fakeRestore();
        WordPressAsyncStatus::query()->create([
            'application_id' => $application->id,
            'type' => WordPressAsyncStatus::PLUGIN,
            'name' => 'akismet',
            'action' => 'install',
            'status' => WordPressAsyncStatus::FINISHED,
        ]);
        // A dead worker's row, older than the job's own time limit.
        $stale = WordPressAsyncStatus::query()->create([
            'application_id' => $application->id,
            'type' => WordPressAsyncStatus::THEME,
            'name' => 'twentytwenty',
            'action' => 'install',
            'status' => WordPressAsyncStatus::IN_PROGRESS,
        ]);
        WordPressAsyncStatus::query()->whereKey($stale->id)->update(['updated_at' => now()->subSeconds(RunWordPressActionJob::TIMEOUT_SECONDS + 60)]);

        $this->restore($user, $application)->assertOk();
        $this->assertTrue(ProjectReplaceMark::running($application->id));
    }

    public function test_a_backup_create_or_delete_watcher_leaves_the_mark_alone(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Event::fake([ClientAreaNotificationRequested::class]);
        ProjectReplaceMark::start($application->id);

        (new WatchBackupTaskJob($application->id, 9, 5, 'create', 'user.instance.backup.create_finished', 'user.instance.backup.create_failed'))->failed();

        $this->assertTrue(ProjectReplaceMark::running($application->id));
    }

    public function test_the_push_watcher_ends_the_mark_of_its_target(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Event::fake([ClientAreaNotificationRequested::class]);
        ProjectReplaceMark::start($application->id);

        // A push the Engine answered without a task fails closed and ends.
        (new WatchPushJob($application->id, $application->id, 'user.instance.push_to_live_finished', 'user.instance.push_to_live_failed', 0))
            ->handle(app(ApplicationSynchronizer::class));

        $this->assertFalse(ProjectReplaceMark::running($application->id));
    }

    public function test_the_push_watcher_keeps_the_mark_while_it_polls(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        ProjectReplaceMark::start($application->id);
        // Engine: core/app/Http/Controllers/TaskController.php:222 -> show (the push task still runs)
        Http::fake(['engine.example.com/api/tasks/15' => Http::response(['data' => ['id' => 15, 'status' => 'running']])]);

        (new WatchPushJob($application->id, $application->id, 'user.instance.push_to_live_finished', 'user.instance.push_to_live_failed', 15))
            ->handle(app(ApplicationSynchronizer::class));

        $this->assertTrue(ProjectReplaceMark::running($application->id));
        Queue::assertPushed(WatchPushJob::class);
    }

    /**
     * One `GET backups` row (Engine `BackupResource`) whose earlier restore
     * finished.
     *
     * @return array<string, mixed>
     */
    private function engineBackup(): array
    {
        // Engine: core/app/Http/Resources/BackupResource.php:12 -> BackupResource::toArray
        return [
            'id' => 5,
            'username' => 'site1',
            'container_id' => 1,
            'kind' => 'manual',
            'note' => null,
            'contents' => ['files' => true, 'databases' => true],
            'async_status' => ['backup' => 'completed', 'restore' => 'completed'],
            'error' => null,
            'size_bytes' => 2048,
            'created_at' => '2026-10-11T12:00:00.000000Z',
            'updated_at' => '2026-10-11T12:00:00.000000Z',
            'items' => [
                // Engine: core/app/Http/Resources/BackupItemResource.php:12 -> BackupItemResource::toArray
                ['id' => 50, 'remote_path' => 'backups/site1/5/home.tar.gz', 'size_bytes' => 1024, 'details' => ['type' => 'files', 'name' => 'home']],
            ],
        ];
    }

    public function test_restore_latest_answers_the_restore_it_queued(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:211 -> BackupController::restore (202)
            self::BACKUPS.'/5/restore' => Http::response(['data' => ['id' => 5, 'async_status' => ['backup' => 'completed', 'restore' => 'pending', 'task_id' => 8]]], 202),
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index (an earlier restore of it finished)
            self::BACKUPS => Http::response(['data' => [$this->engineBackup()]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route: the old CA sent the latest backup's flags here)
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:98
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 5])
            ->assertOk()
            ->assertJsonPath('data.id', 5)
            ->assertJsonPath('data.async_status.restore', 'in_progress')
            ->assertJsonPath('data.async_status.create', 'finished');
    }
}
