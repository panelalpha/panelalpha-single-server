<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;
use PanelAlpha\ClientArea\Projects\PendingProjectDelete;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The backup `202 + task` watcher: it follows
 * the Engine task to its end, re-reads the backup and fires the old
 * `user.instance.backup.*` notification with the `backup` payload the CA renders
 * (`src/apis/Auth.js:408-416`).
 */
class WatchBackupTaskJobTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        return $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function engineBackup(int $id = 5, array $overrides = []): array
    {
        // Engine: core/app/Http/Resources/BackupResource.php:12 -> BackupResource::toArray
        return array_merge([
            'id' => $id,
            'kind' => 'manual',
            'note' => null,
            'contents' => ['files' => true, 'databases' => true],
            'async_status' => ['backup' => 'completed'],
            'error' => null,
            'size_bytes' => 2048,
            'created_at' => '2026-10-10T12:00:00.000000Z',
            'items' => [],
        ], $overrides);
    }

    private function runJob(WatchBackupTaskJob $job): void
    {
        $job->handle();
    }

    /** The Engine closes a task whose worker died as cancelled, with the reason beside the error it never got. */
    #[TestWith(['create', 'user.instance.backup.create_failed'])]
    #[TestWith(['restore', 'user.instance.backup.restore_failed'])]
    public function test_a_task_an_engine_crash_cut_off_says_why_it_failed(string $action, string $failed): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        $reason = 'The backup stopped without finishing. Run the backup again.';

        Http::fake([
            // Engine: core/app/Lib/Task/TaskReconciler.php:248 -> a task retired (`details.reconciled`, no `error`)
            'engine.example.com/api/tasks/7' => Http::response(['data' => ['id' => 7, 'status' => 'cancelled', 'details' => ['action' => 'backup', 'backup_id' => 5, 'reconciled' => $reason]]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5, ['async_status' => ['backup' => 'failed'], 'error' => $reason])]),
        ]);

        $this->runJob(new WatchBackupTaskJob($application->id, 7, 5, $action, 'user.instance.backup.finished', $failed));

        Notification::assertSentTo($user, ApplicationNotification::class, static fn (ApplicationNotification $n): bool => $n->type === $failed && ($n->payload['message'] ?? null) === $reason);
    }

    public function test_a_completed_create_task_notifies_with_the_finished_backup(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();

        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
        Http::fake([
            'engine.example.com/api/tasks/7' => Http::response(['data' => ['id' => 7, 'status' => 'completed', 'details' => ['action' => 'backup', 'backup_id' => 5]]]),
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)]),
        ]);

        $this->runJob(new WatchBackupTaskJob(
            $application->id,
            7,
            5,
            'create',
            'user.instance.backup.create_finished',
            'user.instance.backup.create_failed',
            ['id' => 5],
        ));

        Notification::assertSentTo($user, ApplicationNotification::class, function (ApplicationNotification $notification): bool {
            return $notification->type === 'user.instance.backup.create_finished'
                && $notification->payload['backup']['id'] === 5
                && $notification->payload['backup']['async_status']['create'] === 'finished';
        });
    }

    public function test_a_failed_task_notifies_with_the_engine_message(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();

        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        Http::fake(['engine.example.com/api/tasks/7' => Http::response(['data' => [
            'id' => 7,
            'status' => 'failed',
            'details' => ['action' => 'backup', 'error' => 'Disk full'],
        ]])]);

        $this->runJob(new WatchBackupTaskJob(
            $application->id,
            7,
            5,
            'create',
            'user.instance.backup.create_finished',
            'user.instance.backup.create_failed',
            ['id' => 5],
        ));

        Notification::assertSentTo($user, ApplicationNotification::class, function (ApplicationNotification $notification): bool {
            return $notification->type === 'user.instance.backup.create_failed'
                && $notification->isError === true
                && $notification->payload['message'] === 'Disk full';
        });
    }

    /** The project's delete cancels its running backup: the user who deleted it hears of no failure. */
    public function test_a_backup_its_projects_delete_cancelled_tells_no_failure(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        PendingProjectDelete::mark($application->id);
        $this->cancelledCreate();

        $this->runJob($this->createWatcher($application));

        Notification::assertNothingSent();
    }

    /** Guard: a cancelled backup of a project that stays is still told. */
    public function test_a_cancelled_backup_of_a_project_that_stays_is_still_told(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        $this->cancelledCreate();

        $this->runJob($this->createWatcher($application));

        Notification::assertSentTo($user, ApplicationNotification::class, fn (ApplicationNotification $notification): bool => $notification->type === 'user.instance.backup.create_failed' && $notification->isError);
    }

    private function cancelledCreate(): void
    {
        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
        Http::fake([
            'engine.example.com/api/tasks/7' => Http::response(['data' => ['id' => 7, 'status' => 'cancelled', 'details' => ['action' => 'backup', 'backup_id' => 5]]]),
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5, ['async_status' => ['backup' => 'cancelled']])]),
        ]);
    }

    private function createWatcher(Application $application): WatchBackupTaskJob
    {
        return new WatchBackupTaskJob(
            $application->id,
            7,
            5,
            'create',
            'user.instance.backup.create_finished',
            'user.instance.backup.create_failed',
            ['id' => 5],
        );
    }

    public function test_a_completed_delete_task_notifies_with_the_snapshot_and_never_reads_the_gone_row(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();

        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        Http::fake(['engine.example.com/api/tasks/9' => Http::response(['data' => [
            'id' => 9,
            'status' => 'completed',
            'details' => ['action' => 'delete', 'backup_id' => 5],
        ]])]);

        $this->runJob(new WatchBackupTaskJob(
            $application->id,
            9,
            5,
            'delete',
            'user.instance.backup.delete_finished',
            'user.instance.backup.delete_failed',
            ['id' => 5, 'type' => 'manual'],
        ));

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/backups/5'));
        Notification::assertSentTo($user, ApplicationNotification::class, function (ApplicationNotification $notification): bool {
            return $notification->type === 'user.instance.backup.delete_finished'
                && $notification->payload['backup']['id'] === 5;
        });
    }

    public function test_an_engine_hiccup_redispatches_with_backoff(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake(['engine.example.com/api/tasks/7' => fn () => throw new ConnectionException('down')]);
        Queue::fake();

        $this->runJob(new WatchBackupTaskJob(
            $application->id,
            7,
            5,
            'create',
            'user.instance.backup.create_finished',
            'user.instance.backup.create_failed',
            ['id' => 5],
        ));

        Queue::assertPushed(WatchBackupTaskJob::class, fn (WatchBackupTaskJob $job): bool => $job->hiccupAttempt === 1
            && $job->taskId === 7);
    }

    public function test_the_wall_clock_cap_fails_the_notification(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();

        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        Http::fake(['engine.example.com/api/tasks/7' => Http::response(['data' => ['id' => 7, 'status' => 'running', 'details' => []]])]);

        $this->runJob(new WatchBackupTaskJob(
            $application->id,
            7,
            5,
            'create',
            'user.instance.backup.create_finished',
            'user.instance.backup.create_failed',
            ['id' => 5],
            startedAt: now()->getTimestamp() - (WatchBackupTaskJob::WALL_CLOCK_SECONDS + 1),
        ));

        Notification::assertSentTo($user, ApplicationNotification::class, fn (ApplicationNotification $notification): bool => $notification->type === 'user.instance.backup.create_failed');
    }

    /**
     * A restore can put an older WordPress core back, so the watcher re-reads
     * the versions once it ended; the cached ones would offer no update.
     */
    public function test_a_finished_restore_refreshes_the_wordpress_version_the_project_answers(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();
        Notification::fake();
        Cache::put(ProjectWordPressDetails::cacheKey($application), [
            'facts' => ['version' => '7.2', 'available_updates' => [], 'updates_checked' => true, 'plugins' => []],
            'refreshed_at' => now()->getTimestamp(),
        ], ProjectWordPressDetails::KEEP_SECONDS);

        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
            'engine.example.com/api/tasks/7' => Http::response(['data' => ['id' => 7, 'status' => 'completed', 'details' => ['action' => 'restore', 'backup_id' => 5]]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5, [
                'async_status' => ['backup' => 'completed', 'restore' => 'completed'],
            ])]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:112 (a list)
            'engine.example.com/api/projects/site1/wp/core/updates*' => Http::response(['data' => [
                ['version' => '7.2', 'update_type' => 'minor', 'package_url' => 'https://x'],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/site1/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '7.0.9', 'state' => 'installed']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/site1/wp/plugins*' => Http::response(['data' => []]),
        ]);

        $this->runJob(new WatchBackupTaskJob(
            $application->id,
            7,
            5,
            'restore',
            'user.instance.backup.restore_finished',
            'user.instance.backup.restore_failed',
            ['id' => 5],
        ));

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (the project answer the CA reloads)
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:781 (status.wordpress)
        $project->assertJsonPath('data.version', '7.0.9');
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:771 (status.wordpress_available)
        $project->assertJsonPath('data.update_details.available_updates', ['7.2']);
    }
}
