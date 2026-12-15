<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Jobs\Application\NotifyAutomaticBackupsJob;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectBackupsJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;
use PanelAlpha\EngineClient\EngineConnection;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The end of an automatic backup reaches the project's users:
 * the old panel ran the schedule itself and sent
 * `User\Backup\AutomaticCreateFinished` / `AutomaticCreateFailed` (dev-api
 * app/Jobs/System/CreateAutomaticBackup.php:245,274, broadcast type
 * `user.instance.automatic_backup.create_*`, the `backup` resource beside it).
 * v1's Engine runs the schedule as a `kind: scheduled` backup task, which
 * {@see NotifyAutomaticBackupsJob} reads every minute.
 *
 * Contract: a scheduled backup task that ended since the last read requests
 * the notification once – Community: the bell (`database`) and the user's
 * `private-user.{gravatar_hash}` channel (`broadcast`) – with the backup row
 * the Client Area lists and, on a failure, the Engine's reason; a manual
 * backup, a project the panel does not mirror and the Engine's history
 * before the first read are not announced.
 */
class NotifyAutomaticBackupsJobTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** @var list<string> */
    private array $taskQueries = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Bus::fake([RefreshProjectBackupsJob::class]);
    }

    private function application(User $user): Application
    {
        return $this->syncedApplication($user, 'site1');
    }

    /**
     * An Engine TaskSummary of a backup (Engine core/app/Http/Resources/TaskSummaryResource.php:14-25;
     * `details` from core/app/Lib/Project/ScheduledBackups.php:76).
     *
     * @return array<string, mixed>
     */
    private function task(int $id, string $status, int $backupId, string $kind = 'scheduled', string $username = 'site1', array $details = []): array
    {
        return [
            'id' => $id, 'job_id' => null, 'queue' => 'backups', 'job_type' => 'CreateBackup', 'status' => $status,
            'details' => ['backup_id' => $backupId, 'action' => 'backup', 'kind' => $kind] + $details,
            'username' => $username, 'pid' => null, 'pid_start_time' => null,
            'queued_at' => '2026-11-28T02:00:00Z', 'started_at' => '2026-11-28T02:00:01Z', 'completed_at' => null,
            'failed_at' => null, 'cancelled_at' => null, 'action' => 'backup', 'created_by_token_id' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function engineBackup(int $id, array $overrides = []): array
    {
        // Engine: core/app/Http/Resources/BackupResource.php:12 -> BackupResource::toArray
        return array_merge([
            'id' => $id,
            'kind' => 'scheduled',
            'note' => null,
            'contents' => ['files' => true, 'databases' => true],
            'async_status' => ['backup' => 'completed'],
            'error' => null,
            'size_bytes' => 4096,
            'created_at' => '2026-11-28T02:00:00.000000Z',
            'items' => [],
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     * @param  array<int, array<string, mixed>|null>  $backups  id => Engine backup (null: 404)
     */
    private function fakeEngine(array $tasks, array $backups = []): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91-101 -> TaskController::index
            'engine.example.com/api/tasks*' => function (HttpRequest $request) use ($tasks) {
                $this->taskQueries[] = (string) parse_url($request->url(), PHP_URL_QUERY);

                // Engine: core/app/Http/Controllers/TaskController.php:91
                return Http::response(['data' => $tasks, 'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => count($tasks)]]);
            },
            'engine.example.com/api/projects/site1/backups/*' => function (HttpRequest $request) use ($backups) {
                $id = (int) basename((string) parse_url($request->url(), PHP_URL_PATH));
                $backup = $backups[$id] ?? null;

                // Engine: core/app/Http/Controllers/User/BackupController.php:134 -> show (404 when the backup is gone)
                return $backup === null ? Http::response(['message' => 'Not found.'], 404) : Http::response(['data' => $backup]);
            },
        ]);
    }

    private function runJob(): void
    {
        app()->call([new NotifyAutomaticBackupsJob, 'handle']);
    }

    private function startFromEarlier(): void
    {
        app(PanelSettings::class)->set(NotifyAutomaticBackupsJob::CURSOR.EngineConnection::DEFAULT_ID, '2026-11-28T01:00:00+00:00');
    }

    public function test_the_first_read_only_records_where_to_start(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        Notification::fake();
        $this->fakeEngine([$this->task(1, 'completed', 11)], [11 => $this->engineBackup(11)]);

        $this->runJob();

        Notification::assertNothingSent();
        $this->assertSame([], $this->taskQueries);
        $this->assertNotNull(app(PanelSettings::class)->get(NotifyAutomaticBackupsJob::CURSOR.EngineConnection::DEFAULT_ID));
    }

    public function test_a_finished_automatic_backup_notifies_the_user_once_with_its_row(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        $this->startFromEarlier();
        $this->fakeEngine([
            $this->task(1, 'completed', 11),
            // A manual backup has its own watcher and notification.
            $this->task(2, 'completed', 12, 'manual'),
            // A project the panel does not mirror.
            $this->task(3, 'completed', 13, 'scheduled', 'elsewhere'),
        ], [11 => $this->engineBackup(11)]);

        $this->runJob();
        // The next run reads the same task again (the overlap): not a new end.
        $this->runJob();

        $this->assertStringContainsString('action=backup', $this->taskQueries[0]);
        $this->assertStringContainsString('status=completed%2Cfailed%2Ccancelled', $this->taskQueries[0]);
        $this->assertStringContainsString('scope=all', $this->taskQueries[0]);
        $this->assertStringContainsString('since=2026-11-28T01%3A00%3A00%2B00%3A00', $this->taskQueries[0]);

        Notification::assertSentToTimes($user, ApplicationNotification::class, 1);
        Notification::assertSentTo($user, ApplicationNotification::class, function (ApplicationNotification $notification, array $channels) use ($user, $application): bool {
            $this->assertSame('user.instance.automatic_backup.create_finished', $notification->type);
            $this->assertSame($application->id, $notification->application->id);
            $this->assertSame(['broadcast', 'database'], $channels);
            $this->assertFalse($notification->isError);
            $this->assertFalse($notification->includeInstance);
            $data = $notification->toArray($user);
            $this->assertSame(11, $data['backup']['id']);
            $this->assertTrue($data['enabled']);
            $this->assertSame('Automatic backup of Site1 created.', $data['html_text']);

            return true;
        });
        Bus::assertDispatched(RefreshProjectBackupsJob::class, fn (RefreshProjectBackupsJob $job): bool => $job->applicationId === $application->id);
    }

    public function test_a_failed_automatic_backup_carries_the_engine_reason(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        Notification::fake();
        $this->startFromEarlier();
        $this->fakeEngine([
            $this->task(4, 'failed', 14),
            // A failed backup the Engine no longer has: the task's own error.
            $this->task(5, 'failed', 15, 'scheduled', 'site1', ['error' => 'The backup container is full.']),
            // Nothing says why: the old generic text.
            $this->task(6, 'cancelled', 16),
        ], [
            14 => $this->engineBackup(14, ['async_status' => ['backup' => 'failed'], 'error' => 'The disk is full.']),
            16 => $this->engineBackup(16, ['async_status' => ['backup' => 'failed']]),
        ]);

        $this->runJob();

        Notification::assertSentToTimes($user, ApplicationNotification::class, 3);
        $sent = Notification::sent($user, ApplicationNotification::class)->all();
        $this->assertSame(
            [
                [14, 'Automatic backup of Site1 failed. The disk is full.'],
                [15, 'Automatic backup of Site1 failed. The backup container is full.'],
                [16, 'Automatic backup of Site1 failed. '.NotifyAutomaticBackupsJob::FAILED],
            ],
            array_map(static function (ApplicationNotification $notification) use ($user): array {
                $data = $notification->toArray($user);

                return [$data['backup']['id'], $data['html_text']];
            }, $sent),
        );
        foreach ($sent as $notification) {
            $this->assertSame('user.instance.automatic_backup.create_failed', $notification->type);
            $this->assertTrue($notification->isError);
        }
    }

    public function test_the_notification_goes_out_on_the_users_private_channel(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        Event::fake([BroadcastNotificationCreated::class]);
        $this->startFromEarlier();
        $this->fakeEngine([$this->task(1, 'completed', 11)], [11 => $this->engineBackup(11)]);

        $this->runJob();

        Event::assertDispatched(BroadcastNotificationCreated::class, function (BroadcastNotificationCreated $event) use ($user): bool {
            $this->assertSame('user.instance.automatic_backup.create_finished', $event->broadcastType());
            $this->assertSame(['private-user.'.$user->gravatarHash()], array_map('strval', $event->broadcastOn()));
            $this->assertSame(11, $event->broadcastWith()['backup']['id']);

            return true;
        });
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $user->id, 'type' => 'user.instance.automatic_backup.create_finished']);
    }

    public function test_an_engine_refusing_the_task_list_keeps_its_cursor(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        Notification::fake();
        $this->startFromEarlier();
        // Engine: core/app/Http/Controllers/TaskController.php:91 (an unrestricted token is required for scope=all)
        Http::fake(['engine.example.com/api/tasks*' => Http::response(['message' => 'This token may not read all tasks.'], 403)]);

        $this->runJob();

        Notification::assertNothingSent();
        $this->assertSame('2026-11-28T01:00:00+00:00', app(PanelSettings::class)->get(NotifyAutomaticBackupsJob::CURSOR.EngineConnection::DEFAULT_ID));
    }

    public function test_it_runs_every_minute(): void
    {
        $event = collect(Schedule::events())->first(static fn ($event): bool => $event->description === 'notify-automatic-backups');

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
