<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * "Restore Latest Backup", the security card's one-click restore (old Client
 * Area `BackupActionsMixin` `restoreLatestBackup()`), as two Client Area
 * routes so a REST key and an MCP tool get it too:
 *
 *  - `GET /projects/{id}/wordpress/backups/latest` answers the newest backup
 *    that can be restored (completed with items, not being or half deleted,
 *    holding files or databases), null when none can, and whether a restore
 *    runs (the dialog shows the backup's date);
 *  - `PUT /projects/{id}/wordpress/backups/latest/restore` restores it: the
 *    backup's own files and databases, the files replacing the current ones.
 *    It answers 422 with the old texts while a restore runs or when there is
 *    no backup, and when the backup the caller confirmed is no longer the
 *    latest. It keeps the restore route's `wordpress.manage_backups` and the
 *    service status gate.
 *
 * Both take `wordpress.manage_backups`, as the backup list does: the newest
 * backup names its databases and items.
 *
 * There is no legacy caller of the two routes (the old Client Area picked the
 * backup itself from the list); the citations name the list and restore
 * calls it made.
 *
 * Engine: core/app/Http/Controllers/User/BackupController.php.
 */
class RestoreLatestBackupTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const BACKUPS = 'engine.example.com/api/projects/site1/backups';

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
     * One `GET backups` row (Engine `BackupResource`) with one files and one
     * database item.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function engineBackup(int $id, string $createdAt, array $overrides = []): array
    {
        // Engine: core/app/Http/Resources/BackupResource.php:12 -> BackupResource::toArray
        return array_merge([
            'id' => $id,
            'username' => 'site1',
            'container_id' => 1,
            'kind' => 'manual',
            'note' => null,
            'contents' => ['files' => true, 'databases' => true],
            'async_status' => ['backup' => 'completed', 'source' => 'api'],
            'error' => null,
            'size_bytes' => 2048,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
            'items' => [
                // Engine: core/app/Http/Resources/BackupItemResource.php:12 -> BackupItemResource::toArray
                ['id' => $id * 10, 'remote_path' => "backups/site1/{$id}/home.tar.gz", 'size_bytes' => 1024, 'details' => ['type' => 'files', 'name' => 'home']],
                ['id' => $id * 10 + 1, 'remote_path' => "backups/site1/{$id}/database-site1_wp.sql.gz", 'size_bytes' => 1024, 'details' => ['type' => 'database', 'name' => 'site1_wp']],
            ],
        ], $overrides);
    }

    /**
     * The Engine's backups list, and its `202` to a restore of any of them.
     *
     * @param  list<array<string, mixed>>  $backups
     */
    private function fakeEngine(array $backups): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:211 -> BackupController::restore (202)
            self::BACKUPS.'/*/restore' => static fn (HttpRequest $request) => Http::response(['data' => [
                'id' => (int) explode('/', $request->url())[7],
                'async_status' => ['backup' => 'completed', 'restore' => 'pending', 'task_id' => 8],
            ]], 202),
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
            self::BACKUPS => Http::response(['data' => $backups]),
        ]);
    }

    /**
     * Newer backups that cannot be restored, around the one that can.
     *
     * @return list<array<string, mixed>>
     */
    private function mixedBackups(): array
    {
        return [
            $this->engineBackup(9, '2026-10-15T12:00:00.000000Z', ['async_status' => ['backup' => 'running']]),
            $this->engineBackup(8, '2026-10-14T12:00:00.000000Z', ['async_status' => ['backup' => 'failed']]),
            $this->engineBackup(7, '2026-10-13T12:00:00.000000Z', ['async_status' => ['backup' => 'completed', 'delete' => 'running']]),
            $this->engineBackup(6, '2026-10-12T12:00:00.000000Z', ['items' => []]),
            $this->engineBackup(4, '2026-10-10T12:00:00.000000Z'),
            $this->engineBackup(5, '2026-10-11T12:00:00.000000Z', [
                'kind' => 'scheduled',
                'contents' => ['files' => false, 'databases' => true],
                'async_status' => ['backup' => 'completed', 'restore' => 'completed'],
            ]),
        ];
    }

    public function test_latest_answers_the_newest_backup_that_can_be_restored(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine($this->mixedBackups());

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148 (new route: the old CA picked the latest from this list)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:51 (new: the dialog reads `data.date`, `data.directory`, `data.database`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups/latest")
            ->assertOk()
            ->assertJsonPath('data.id', 5)
            ->assertJsonPath('data.date', 1791720000)
            ->assertJsonPath('data.directory', false)
            ->assertJsonPath('data.database', true)
            ->assertJsonPath('restore_in_progress', false);
    }

    public function test_latest_answers_null_without_a_backup_and_reports_a_running_restore(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([
            $this->engineBackup(4, '2026-10-10T12:00:00.000000Z', ['async_status' => ['backup' => 'failed', 'restore' => 'running']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148 (new route: the old CA picked the latest from this list)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups/latest")
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('restore_in_progress', true);
    }

    public function test_restore_latest_restores_what_the_newest_backup_holds(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        $this->fakeEngine($this->mixedBackups());

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route: the old CA sent the latest backup's flags here)
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:339
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 5])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', 5);

        // A database-only backup restores the databases only (old `restoreDirectory: !!item.directory`).
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/backups/5/restore')
            && $request->data() === ['confirm' => true, 'exclude' => ['files' => true]]);
        Queue::assertPushed(WatchBackupTaskJob::class, static fn (WatchBackupTaskJob $job): bool => $job->action === 'restore'
            && $job->backupId === 5
            && $job->taskId === 8);
    }

    public function test_restore_latest_replaces_the_files_of_a_full_backup(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        $this->fakeEngine([
            $this->engineBackup(4, '2026-10-10T12:00:00.000000Z'),
            $this->engineBackup(3, '2026-10-09T12:00:00.000000Z'),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 4])
            ->assertOk();

        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/backups/4/restore')
            && $request->data() === ['confirm' => true, 'delete_existing_files' => true]);
    }

    public function test_restore_latest_is_refused_while_a_restore_runs(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([
            $this->engineBackup(4, '2026-10-10T12:00:00.000000Z'),
            $this->engineBackup(3, '2026-10-09T12:00:00.000000Z', ['async_status' => ['backup' => 'completed', 'restore' => 'pending']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (message)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 4])
            ->assertStatus(422)
            ->assertJsonPath('message', BackupService::RESTORE_IN_PROGRESS);

        $this->assertNoRestoreSent();
    }

    public function test_a_restore_by_id_is_refused_while_another_restore_runs(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $backups = [
            $this->engineBackup(4, '2026-10-10T12:00:00.000000Z'),
            $this->engineBackup(3, '2026-10-09T12:00:00.000000Z', ['async_status' => ['backup' => 'completed', 'restore' => 'running']]),
        ];
        // Engine: core/app/Http/Controllers/User/BackupController.php:147 -> BackupController::show
        Http::fake([self::BACKUPS.'/4' => Http::response(['data' => $backups[0]])]);
        $this->fakeEngine($backups);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (message)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/4/restore", ['restoreDatabase' => true, 'confirm' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', BackupService::RESTORE_IN_PROGRESS);

        $this->assertNoRestoreSent();
    }

    public function test_restore_latest_is_refused_without_a_backup_to_restore(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([
            $this->engineBackup(4, '2026-10-10T12:00:00.000000Z', ['async_status' => ['backup' => 'running']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (message)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 4])
            ->assertStatus(422)
            ->assertJsonPath('message', BackupService::NO_BACKUP_TO_RESTORE);

        $this->assertNoRestoreSent();
    }

    /**
     * With no backup there is nothing the caller could have confirmed: the
     * answer says so rather than asking for the backup's id.
     */
    public function test_restore_latest_without_a_backup_says_so_whatever_the_body(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([]);

        foreach ([[], ['restoreDirectory' => true]] as $body) {
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
            // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (message)
            $this->actingAs($user)
                ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", $body)
                ->assertStatus(422)
                ->assertJsonPath('message', BackupService::NO_BACKUP_TO_RESTORE);
        }

        $this->assertNoRestoreSent();
    }

    public function test_restore_latest_is_refused_when_a_newer_backup_became_the_latest(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([
            $this->engineBackup(5, '2026-10-11T12:00:00.000000Z'),
            $this->engineBackup(4, '2026-10-10T12:00:00.000000Z'),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route: the dialog confirmed backup 4)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (message)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 4])
            ->assertStatus(422)
            ->assertJsonPath('message', BackupService::LATEST_BACKUP_CHANGED);

        $this->assertNoRestoreSent();
    }

    public function test_restore_latest_refuses_a_request_that_withdraws_the_confirmation(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([$this->engineBackup(4, '2026-10-10T12:00:00.000000Z')]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 4, 'confirm' => false])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (the modal shows the error)
            ->assertJsonValidationErrors('confirm');

        $this->assertNoRestoreSent();
    }

    public function test_restore_latest_and_the_latest_read_need_the_backups_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([$this->engineBackup(4, '2026-10-10T12:00:00.000000Z')]);
        $this->denyPrivilege('wordpress.manage_backups');

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 4])->assertForbidden();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148 (new route: the newest backup, with the list's privilege)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/backups/latest")->assertForbidden();

        $this->assertNoRestoreSent();
    }

    public function test_restore_latest_is_refused_for_a_service_that_is_not_active(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([$this->engineBackup(4, '2026-10-10T12:00:00.000000Z')]);
        $this->app->instance(ServiceStatusGate::class, new class implements ServiceStatusGate
        {
            public function projectRefusal(Application $application): ?string
            {
                return self::SUSPENDED;
            }

            public function serviceRefusal(Authenticatable $user, int $serviceId): ?string
            {
                return self::SUSPENDED;
            }
        });

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (message)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 4])
            ->assertForbidden()
            ->assertJsonPath('message', ServiceStatusGate::SUSPENDED);

        $this->assertNoRestoreSent();
    }

    /**
     * The backup the caller confirmed is required, as the by-id route refuses an
     * empty body; nothing reaches the Engine.
     */
    public function test_restore_latest_refuses_a_body_without_the_confirmed_backup(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([$this->engineBackup(4, '2026-10-10T12:00:00.000000Z')]);

        foreach ([[], ['restoreDirectory' => true, 'restoreDatabase' => true], ['backup_id' => 4]] as $body) {
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
            $this->actingAs($user)
                ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", $body)
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (the modal shows the error)
                ->assertJsonValidationErrors('backupId');
        }

        $this->assertNoRestoreSent();
    }

    /**
     * The by-id route's part flags pick what the latest restore
     * brings back, as they do there; a body that picks neither is refused
     * with that route's message.
     */
    public function test_restore_latest_takes_the_by_id_routes_part_flags(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        $this->fakeEngine([$this->engineBackup(4, '2026-10-10T12:00:00.000000Z')]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 4, 'restoreDirectory' => false, 'restoreDatabase' => false])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (the modal shows the error)
            ->assertJsonPath('errors.restoreDirectory.0', 'Choose files or databases to restore.');
        $this->assertNoRestoreSent();

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/latest/restore", ['backupId' => 4, 'restoreDatabase' => true])
            ->assertOk();

        // The full backup restores its databases only (the by-id route's `exclude.files`).
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/backups/4/restore')
            && $request->data() === ['confirm' => true, 'exclude' => ['files' => true]]);
    }

    public function test_both_routes_require_authentication(): void
    {
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148 (new route)
        $this->getJson('/api/projects/1/wordpress/backups/latest')->assertUnauthorized();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new route)
        $this->putJson('/api/projects/1/wordpress/backups/latest/restore')->assertUnauthorized();
    }

    public function test_the_two_routes_are_mcp_tools(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        Queue::fake();
        $this->fakeEngine([$this->engineBackup(4, '2026-10-10T12:00:00.000000Z')]);
        config(['sanctum.stateful' => []]);
        $this->app['auth']->forgetGuards();
        $key = (string) app(UserApiTokens::class)->create($user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];

        $latest = $this->toolCall($key, 'backup_latest_get', ['name' => 'site1']);
        $this->assertFalse($latest['isError'] ?? true);
        $this->assertSame(4, json_decode((string) ($latest['content'][0]['text'] ?? ''), true)['data']['data']['id'] ?? null);

        $restore = $this->toolCall($key, 'backup_restore_latest', ['name' => 'site1', 'backup_id' => 4, 'confirm' => true]);
        $this->assertFalse($restore['isError'] ?? true);
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/backups/4/restore'));
    }

    private function assertNoRestoreSent(): void
    {
        Http::assertNotSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/restore'));
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $key, string $tool, array $arguments): array
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }
}
