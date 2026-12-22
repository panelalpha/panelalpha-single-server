<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Contracts\BackupLimits;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Support\EngineText;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The WordPress backup routes, backed by the
 * Engine's backup endpoints (classic and container projects alike).
 *
 * Contract:
 *  - CA `reloadBackups`: `Api.get('/instances/{id}/wordpress/backups')` reads
 *    `response.data.data` (rows) and `response.data.meta.usage`
 *    (`Backups.vue:263-270`); each row's `id`/`name`/`date`(s)/`size`(bytes)/
 *    `type`/`version`/`note`/`directory`/`database`/`async_status`/`items` is
 *    read (`BackupActionsMixin.js:12-14,59,114,244,328,439`).
 *  - CA `createBackup`: `Api.post('/instances/{id}/wordpress/backups', formData)`
 *    (`BackupActionsMixin.js:244`) sends `backupDirectory`/`backupDatabase`/
 *    `backupNote`.
 *  - CA `restoreBackup`: `Api.put('…/backups/{id}/restore', formData)`
 *    (`BackupActionsMixin.js:328`) sends `restoreDatabase`/`restoreDirectory`/
 *    `deleteExistingFiles`.
 *  - CA `deleteBackup`: `Api.delete('…/backups/{id}')` (`BackupActionsMixin.js:59`).
 *  - CA `downloadBackup`: opens `…/backups/{id}/item/{item}/download` by hand
 *    (`BackupActionsMixin.js:439`).
 *  - CA automatic backup: `fetchData.js:94,110` GET/PUT
 *    `/instances/{id}/wordpress/automatic-backup`.
 *  - CA reads `meta.usage.{manual_backups_number,automatic_backups_number,backups_size}.{total,max}`
 *    (`Backups.vue:429,437`).
 *
 * Engine: core/app/Http/Controllers/User/BackupController.php (see the
 * per-test `// Engine:` citations) and
 * core/app/Http/Controllers/User/BackupScheduleController.php.
 */
class BackupTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): \PanelAlpha\ClientArea\Models\Application
    {
        return $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
    }

    /**
     * One `GET backups` row (Engine `BackupResource`).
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
            'items' => [
                // Engine: core/app/Http/Resources/BackupItemResource.php:12 -> BackupItemResource::toArray
                // Engine: core/app/System/Project/Backup/BackupTransfer.php:95 -> details stores details.type/name/sha256
                ['id' => 9, 'remote_path' => 'backups/site1/5/home.tar.gz', 'size_bytes' => 2048, 'details' => ['type' => 'files', 'name' => 'home', 'scope' => 'home', 'sha256' => str_repeat('a', 64)]],
                ['id' => 10, 'remote_path' => 'backups/site1/5/database-site1_wp.sql.gz', 'size_bytes' => 1024, 'details' => ['type' => 'database', 'name' => 'site1_wp', 'sha256' => str_repeat('b', 64)]],
            ],
        ], $overrides);
    }

    public function test_list_returns_the_backups_and_the_usage_in_the_old_shape(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
        Http::fake(['engine.example.com/api/projects/site1/backups' => Http::response(['data' => [
            $this->engineBackup(5),
            $this->engineBackup(6, ['kind' => 'scheduled', 'size_bytes' => 1024, 'contents' => ['files' => true, 'databases' => false]]),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:98
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.id', 5)
            ->assertJsonPath('data.0.type', 'manual')
            ->assertJsonPath('data.0.size', 2048)
            ->assertJsonPath('data.0.date', 1791633600)
            ->assertJsonPath('data.0.async_status.create', 'finished')
            ->assertJsonPath('data.0.items.0.id', 9)
            ->assertJsonPath('data.1.type', 'automatic')
            ->assertJsonPath('meta.usage.manual_backups_number.total', 1)
            ->assertJsonPath('meta.usage.automatic_backups_number.total', 1)
            // The size is in GB with two decimals (old `AbstractBackups::usage()`): 3 KB is 0.
            ->assertJsonPath('meta.usage.backups_size.total', 0)
            ->assertJsonPath('meta.usage.backups_size.max', null);
    }

    /**
     * The Engine lists a deleted backup until its delete task ends
     * (`async_status.delete` pending, then running): it no longer counts
     * against the manual limit, so a backup made right after the delete is
     * not refused. A delete that failed leaves the backup counted.
     */
    public function test_a_backup_being_deleted_does_not_count_against_the_manual_limit(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->app->instance(BackupLimits::class, new class implements BackupLimits
        {
            public function limitsFor(Application $application): array
            {
                return ['manual_max' => 1, 'automatic_max' => null, 'size_max' => 1, 'exclude_from_disk_quota' => true];
            }
        });

        Queue::fake();
        $listed = [
            // Engine: core/app/Http/Controllers/User/BackupController.php:337 -> destroy sets the delete status before its task
            $this->engineBackup(4, ['async_status' => ['backup' => 'completed', 'delete' => 'pending'], 'size_bytes' => 2 * 1073741824]),
            $this->engineBackup(3, ['async_status' => ['backup' => 'completed', 'delete' => 'running']]),
        ];
        Http::fake(function (HttpRequest $request) use (&$listed) {
            if (str_ends_with($request->url(), '/api/backup-containers')) {
                // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
                return Http::response(['data' => [
                    ['id' => 3, 'name' => 'local', 'driver' => 'local', 'location' => '/var/backups', 'has_credentials' => false, 'created_at' => '2026-10-01T00:00:00.000000Z', 'updated_at' => '2026-10-01T00:00:00.000000Z'],
                ]]);
            }
            if (str_contains($request->url(), '/api/projects/site1/backups') && $request->method() === 'GET') {
                // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
                return Http::response(['data' => $listed]);
            }
            if (str_ends_with($request->url(), '/api/projects/site1/backups') && $request->method() === 'POST') {
                // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
                return Http::response(['data' => $this->engineBackup(5, ['async_status' => ['backup' => 'pending', 'source' => 'api', 'task_id' => 7]])], 202);
            }
            if (str_ends_with($request->url(), '/api/projects/site1/mysql/databases')) {
                // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:56 -> index (the project has a database)
                return Http::response(['data' => [['database' => 'site1_wp', 'size_bytes' => 0]]]);
            }

            return null;
        });

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backups-usage.ts:40
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('meta.usage.manual_backups_number.total', 0)
            ->assertJsonPath('meta.usage.backups_size.total', 0);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true])
            ->assertOk();

        // A failed delete leaves the backup: it counts again.
        $listed = [$this->engineBackup(4, ['async_status' => ['backup' => 'completed', 'delete' => 'failed']])];
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/CreateBackupModal.vue:230
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.0', BackupService::LIMIT_REACHED);
    }

    /**
     * A create refused by the plan's backup size (`backups_maximum_size`, GB)
     * names the size limit and what the backups take, not the count's limit.
     */
    public function test_a_create_refused_by_the_size_limit_names_the_size_limit(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->limits(manual: 3, size: 1);
        $listed = [$this->engineBackup(4, ['size_bytes' => (int) (1.25 * 1073741824)])];
        $this->fakeBackupEngine($listed);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/CreateBackupModal.vue:235 (the modal shows the error)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.0', sprintf(BackupService::SIZE_LIMIT_REACHED, '1.25', '1'));
    }

    public function test_a_failed_backup_does_not_count_against_the_manual_limit(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->limits(manual: 1, size: null);
        // Engine: core/app/Http/Resources/BackupResource.php:12 -> a failed create keeps its row with the error and no size
        $listed = [$this->engineBackup(4, ['async_status' => ['backup' => 'failed', 'source' => 'api'], 'error' => 'Nothing to back up', 'size_bytes' => 0, 'items' => []])];
        $this->fakeBackupEngine($listed);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backups-usage.ts:40
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('meta.usage.manual_backups_number.total', 0);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true])
            ->assertOk();
    }

    private function limits(?int $manual, ?int $size): void
    {
        $this->app->instance(BackupLimits::class, new class($manual, $size) implements BackupLimits
        {
            public function __construct(private readonly ?int $manual, private readonly ?int $size) {}

            public function limitsFor(Application $application): array
            {
                return ['manual_max' => $this->manual, 'automatic_max' => null, 'size_max' => $this->size, 'exclude_from_disk_quota' => true];
            }
        });
    }

    /**
     * The Engine's backup list (`$listed`), its one container and a create that
     * answers a new pending row.
     *
     * @param  list<array<string, mixed>>  $listed
     */
    private function fakeBackupEngine(array $listed): void
    {
        Queue::fake();
        Http::fake(function (HttpRequest $request) use ($listed) {
            if (str_ends_with($request->url(), '/api/backup-containers')) {
                // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
                return Http::response(['data' => [
                    ['id' => 3, 'name' => 'local', 'driver' => 'local', 'location' => '/var/backups', 'has_credentials' => false, 'created_at' => '2026-10-01T00:00:00.000000Z', 'updated_at' => '2026-10-01T00:00:00.000000Z'],
                ]]);
            }
            if (str_contains($request->url(), '/api/projects/site1/backups') && $request->method() === 'GET') {
                // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
                return Http::response(['data' => $listed]);
            }
            if (str_ends_with($request->url(), '/api/projects/site1/backups') && $request->method() === 'POST') {
                // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
                return Http::response(['data' => $this->engineBackup(5, ['async_status' => ['backup' => 'pending', 'source' => 'api', 'task_id' => 7]])], 202);
            }
            if (str_ends_with($request->url(), '/api/projects/site1/mysql/databases')) {
                // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:56 -> index (the project has a database)
                return Http::response(['data' => [['database' => 'site1_wp', 'size_bytes' => 0]]]);
            }

            return null;
        });
    }

    public function test_create_starts_a_backup_with_the_one_container_and_watches_the_task(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [
                ['id' => 3, 'name' => 'local', 'driver' => 'local', 'location' => '/var/backups', 'has_credentials' => false, 'created_at' => '2026-10-01T00:00:00.000000Z', 'updated_at' => '2026-10-01T00:00:00.000000Z'],
            ]]),
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => $this->engineBackup(5, [
                'async_status' => ['backup' => 'pending', 'source' => 'api', 'task_id' => 7],
            ])], 202),
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:56 -> index (the project has a database)
            'engine.example.com/api/projects/site1/mysql/databases' => Http::response(['data' => [['database' => 'site1_wp', 'size_bytes' => 0]]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:339
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", [
                'backupDirectory' => true,
                'backupDatabase' => false,
                'backupNote' => 'Before update',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', 5);

        Http::assertSent(fn ($r) => $r->method() === 'POST'
            && str_ends_with($r->url(), '/api/projects/site1/backups')
            && $r['container'] === '3'
            && $r['files'] === true
            && $r['databases'] === false
            && $r['note'] === 'Before update');

        Queue::assertPushed(WatchBackupTaskJob::class, fn (WatchBackupTaskJob $job): bool => $job->applicationId === $application->id
            && $job->taskId === 7
            && $job->action === 'create'
            && $job->finishedType === 'user.instance.backup.create_finished'
            && $job->failedType === 'user.instance.backup.create_failed');

        // An API client names the note as the backups answer it (`note`): it is kept, and `backupNote` wins when both come.
        foreach ([[['note' => 'Read back'], 'Read back'], [['note' => 'Read back', 'backupNote' => 'From the form'], 'From the form']] as [$sent, $kept]) {
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131 (the CA sends `backupNote`; `note` is new)
            // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
            $this->actingAs($user)
                ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true] + $sent)
                ->assertOk();

            Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/api/projects/site1/backups') && $r['note'] === $kept);
        }
    }

    /**
     * A control-panel server's backups can be incremental (1.x `mode`): the
     * list answers each backup's mode and the backup a full one was converted
     * from, and a convert asks the server for a full backup made of the
     * incremental one. An Engine's backups are all full: a convert there
     * makes a new backup, as before, without the field the Engine refuses.
     */
    public function test_a_control_panel_servers_incremental_backup_lists_its_mode_and_converts_to_a_full_one(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        // Defensive (not an Engine shape): a control-panel server's backups answer `mode` and `convert_from_id`.
        $incremental = $this->engineBackup(6, ['kind' => 'scheduled', 'mode' => 'incremental', 'convert_from_id' => null]);
        $converted = $this->engineBackup(7, ['mode' => 'full', 'convert_from_id' => 6, 'async_status' => ['backup' => 'pending', 'task_id' => 8]]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
            'engine.example.com/api/projects/site1/backups' => Http::sequence()
                ->push(['data' => [$converted, $incremental, $this->engineBackup(5)]])
                // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
                ->push(['data' => $converted], 202)
                // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
                ->push(['data' => $this->engineBackup(9)], 202),
            // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
            'engine.example.com/api/backup-containers' => Http::response(['data' => [
                ['id' => 3, 'name' => 'local', 'driver' => 'local', 'location' => '/var/backups', 'has_credentials' => false, 'created_at' => '2026-10-01T00:00:00.000000Z', 'updated_at' => '2026-10-01T00:00:00.000000Z'],
            ]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:147 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/6' => Http::response(['data' => $incremental]),
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)]),
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:56 -> index (the project has a database)
            'engine.example.com/api/projects/site1/mysql/databases' => Http::response(['data' => [['database' => 'site1_wp', 'size_bytes' => 0]]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/BackupsTable.vue:119 (the convert button of an incremental row)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.mode', 'full')
            ->assertJsonPath('data.0.convert_from_id', 6)
            ->assertJsonPath('data.1.mode', 'incremental')
            ->assertJsonPath('data.1.convert_from_id', null)
            ->assertJsonPath('data.2.mode', 'full');

        // CA: src/frontend/client-area/src/entities/project/ui/backups/CreateBackupModal.vue:227 (`convert_from_id`)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true, 'convert_from_id' => 6])
            ->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/api/projects/site1/backups') && ($r->data()['convert_from'] ?? null) === 6);

        // A full backup's convert is a plain new backup.
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true, 'convert_from_id' => 5])
            ->assertOk();
        $creates = Http::recorded(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/api/projects/site1/backups'))->values();
        $this->assertCount(2, $creates);
        $this->assertArrayNotHasKey('convert_from', $creates[1][0]->data());
    }

    /**
     * The Engine's new row repeats the parts it was asked for, even a database
     * the project does not have.
     */
    public function test_a_backup_asked_with_a_database_on_a_project_without_one_does_not_answer_a_database(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        $databases = [];
        Http::fake([
            // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
            'engine.example.com/api/backup-containers' => Http::response(['data' => [
                ['id' => 3, 'name' => 'local', 'driver' => 'local', 'location' => '/var/backups', 'has_credentials' => false, 'created_at' => '2026-10-01T00:00:00.000000Z', 'updated_at' => '2026-10-01T00:00:00.000000Z'],
            ]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => $this->engineBackup(5, [
                'async_status' => ['backup' => 'pending', 'source' => 'api', 'task_id' => 7],
                'items' => [],
            ])], 202),
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:56 -> index
            'engine.example.com/api/projects/site1/mysql/databases' => function () use (&$databases) {
                return Http::response(['data' => $databases]);
            },
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true])
            ->assertOk()
            ->assertJsonPath('data.database', false)
            ->assertJsonPath('data.directory', true);

        // A project with a database keeps the flag it asked for.
        $databases = [['database' => 'site1_wp', 'size_bytes' => 0]];
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true])
            ->assertOk()
            ->assertJsonPath('data.database', true);
    }

    /**
     * A note over the Engine's 255 characters is refused before the Engine,
     * under the field the form sends (`backupNote`), not the Engine's `note`.
     */
    public function test_a_note_over_255_characters_is_refused_under_backup_note(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Requests/BackupStoreRequest.php:26 -> BackupStoreRequest::rules (note max:255)
        Http::fake(['engine.example.com/*' => Http::response(['message' => 'The note field must not be greater than 255 characters.', 'errors' => ['note' => ['The note field must not be greater than 255 characters.']]], 422)]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/CreateBackupModal.vue:230 (the modal shows the error)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", [
                'backupDirectory' => true,
                'backupDatabase' => false,
                'backupNote' => str_repeat('n', 256),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['backupNote']);

        Http::assertNothingSent();
    }

    /**
     * A backup that failed answers the reason the Engine stored
     * (`BackupResource::error`), not only `async_status.create: failed`.
     */
    public function test_a_failed_backup_answers_the_engines_reason(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $reason = "Nothing to back up: 'site1' has no databases or volumes, and the backup was asked for its databases only.";

        // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
        Http::fake(['engine.example.com/api/projects/site1/backups' => Http::response(['data' => [
            $this->engineBackup(5, ['async_status' => ['backup' => 'failed', 'source' => 'api'], 'error' => $reason, 'size_bytes' => 0, 'items' => []]),
            $this->engineBackup(6),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/BackupsView.vue:530 (async_status; new: `error`, the failure reason)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.async_status.create', 'failed')
            ->assertJsonPath('data.0.error', $reason)
            ->assertJsonPath('data.1.error', null);
    }

    /**
     * The manual backup limit counts the Engine's
     * backups, so the limit check and the Engine create are one step under
     * the project's lock; a parallel start waits and counts the new backup.
     */
    public function test_create_holds_the_projects_lock_from_the_limit_check_to_the_engine_row(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $lock = BackupService::START_LOCK.$application->id;

        Queue::fake();
        $heldDuringCreate = null;
        Http::fake([
            // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
            'engine.example.com/api/backup-containers' => Http::response(['data' => [
                ['id' => 3, 'name' => 'local', 'driver' => 'local', 'location' => '/var/backups', 'has_credentials' => false, 'created_at' => '2026-10-01T00:00:00.000000Z', 'updated_at' => '2026-10-01T00:00:00.000000Z'],
            ]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
            'engine.example.com/api/projects/site1/backups' => function () use (&$heldDuringCreate, $lock) {
                $heldDuringCreate = ! Cache::lock($lock, 5)->get();

                // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
                return Http::response(['data' => $this->engineBackup(5, ['async_status' => ['backup' => 'pending', 'source' => 'api', 'task_id' => 7]])], 202);
            },
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:56 -> index (the project has a database)
            'engine.example.com/api/projects/site1/mysql/databases' => Http::response(['data' => [['database' => 'site1_wp', 'size_bytes' => 0]]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true])
            ->assertOk();

        $this->assertTrue($heldDuringCreate);
        // Released once the Engine has the row.
        $this->assertTrue(Cache::lock($lock, 5)->get());
        Cache::lock($lock)->forceRelease();
    }

    public function test_create_refuses_when_no_backup_container_is_configured(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        Http::fake(['engine.example.com/api/backup-containers' => Http::response(['data' => []])]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/CreateBackupModal.vue:230
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors('0');

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/backups') && $r->method() === 'POST');
    }

    public function test_list_reports_each_items_own_contents(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The backup holds files and a database; each item reports only its own
        // contents from the Engine item `details.type`.
        // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
        Http::fake(['engine.example.com/api/projects/site1/backups' => Http::response(['data' => [
            $this->engineBackup(5, ['contents' => ['files' => true, 'databases' => true]]),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:54 (the directory/database label)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.items.0.directory', true)
            ->assertJsonPath('data.0.items.0.database', false)
            ->assertJsonPath('data.0.items.1.directory', false)
            ->assertJsonPath('data.0.items.1.database', true);
    }

    /**
     * A DinD named-volume item is the Engine's third item type; it is neither
     * the CA's files archive nor a database dump, so it reports both false
     * rather than copying the backup-level flags.
     */
    public function test_list_reports_a_volume_item_as_neither_files_nor_database(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/System/Project/Backup/BackupCapture.php:129 -> a DinD named volume is item type 'volume'
        Http::fake(['engine.example.com/api/projects/site1/backups' => Http::response(['data' => [
            $this->engineBackup(5, ['items' => [
                ['id' => 11, 'remote_path' => 'backups/site1/5/volume-db.tar.gz', 'size_bytes' => 512, 'details' => [
                    'type' => 'volume', 'name' => 'db', 'docker_name' => 'site1-db', 'sha256' => str_repeat('c', 64),
                ]],
            ]]),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:54 (the directory/database label)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.items.0.directory', false)
            ->assertJsonPath('data.0.items.0.database', false);
    }

    public function test_list_reports_item_type_name_and_backup_parts(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
        Http::fake(['engine.example.com/api/projects/site1/backups' => Http::response(['data' => [
            $this->engineBackup(5, ['items' => [
                ['id' => 9, 'remote_path' => 'backups/site1/5/files.tar.gz', 'size_bytes' => 1, 'details' => ['type' => 'files', 'name' => 'files']],
                ['id' => 10, 'remote_path' => 'backups/site1/5/volume-db.tar.gz', 'size_bytes' => 1, 'details' => ['type' => 'volume', 'name' => 'db']],
                ['id' => 11, 'remote_path' => 'backups/site1/5/database-app.sql.gz', 'size_bytes' => 1, 'details' => ['type' => 'database', 'name' => 'app']],
            ]]),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:279 (directory, database, items)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.items.0.type', 'files')
            ->assertJsonPath('data.0.items.0.name', 'files')
            ->assertJsonPath('data.0.items.0.directory', true)
            ->assertJsonPath('data.0.items.1.type', 'volume')
            ->assertJsonPath('data.0.items.1.name', 'db')
            ->assertJsonPath('data.0.items.1.directory', false)
            ->assertJsonPath('data.0.items.1.database', false)
            ->assertJsonPath('data.0.items.2.type', 'database')
            ->assertJsonPath('data.0.directory', true)
            ->assertJsonPath('data.0.database', true)
            ->assertJsonPath('data.0.parts.files', true)
            ->assertJsonPath('data.0.parts.volumes', ['db'])
            ->assertJsonPath('data.0.parts.databases', ['app']);
    }

    public function test_list_reports_null_parts_without_items_or_while_the_backup_is_running(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
        Http::fake(['engine.example.com/api/projects/site1/backups' => Http::response(['data' => [
            $this->engineBackup(5, ['items' => []]),
            $this->engineBackup(6, ['async_status' => ['backup' => 'running']]),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-parts.ts:7 (items)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.parts', null)
            ->assertJsonCount(2, 'data.1.items')
            ->assertJsonPath('data.1.parts', null);
    }

    public function test_list_reports_null_parts_when_no_item_has_a_known_type(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
        Http::fake(['engine.example.com/api/projects/site1/backups' => Http::response(['data' => [
            $this->engineBackup(5, ['items' => [
                ['id' => 9, 'remote_path' => 'backups/site1/5/archive.tar.gz', 'size_bytes' => 1, 'details' => []],
            ]]),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:279 (items)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.items.0.type', null)
            ->assertJsonPath('data.0.parts', null);
    }

    public function test_restore_rejects_a_request_that_bypasses_the_ca_confirmation(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Defensive (not an Engine shape): the refusal happens before any Engine call.
        Http::fake(['engine.example.com/*' => Http::response([], 200)]);

        // The CA's modal is the confirmation and sends no `confirm` field
        // (BackupActionsMixin.js:310-337); an explicit `confirm:false` bypasses
        // it and is refused.
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/5/restore", [
                'restoreDirectory' => true,
                'restoreDatabase' => true,
                'confirm' => false,
            ])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (the modal shows the error)
            ->assertJsonValidationErrors('confirm');

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/backups/5/restore'));
    }

    public function test_restore_refuses_a_body_that_picks_neither_the_files_nor_the_databases(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show
        Http::fake(['engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)])]);

        // `{}` is refused with 422, as the old BackupController::restore refused it (parity); the REST reference
        // (backup_restore's definition) says so.
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 always sends both flags.
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/5/restore")
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (the modal refuses a restore with neither part and shows its error)
            ->assertJsonPath('errors.restoreDirectory.0', 'Choose files or databases to restore.');

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/backups/5/restore'));
    }

    /**
     * Another project's backup is not found whatever the body, as a download
     * or a delete of it is: a refusal of the body would confirm that it exists.
     */
    public function test_restore_of_another_projects_backup_is_not_found_whatever_the_body(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show (404 for another project's backup)
        Http::fake(['engine.example.com/api/projects/site1/backups/383' => Http::response(['message' => 'Backup not found'], 404)]);

        foreach ([[], ['restoreDirectory' => false, 'restoreDatabase' => false], ['restoreDirectory' => true, 'confirm' => false]] as $body) {
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
            $this->actingAs($user)
                ->putJson("/api/projects/{$application->id}/wordpress/backups/383/restore", $body)
            // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (the modal shows the error)
                ->assertNotFound();
        }

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/backups/383/restore'));
    }

    public function test_restore_maps_the_ca_booleans_to_the_engine_filter(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        // Engine: core/app/Http/Controllers/User/BackupController.php:211 -> BackupController::restore (202)
        Http::fake([
            'engine.example.com/api/projects/site1/backups/5/restore' => Http::response(['data' => $this->engineBackup(5, [
                'async_status' => ['restore' => 'pending', 'task_id' => 8],
            ])], 202),
            // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index (no restore of the project runs)
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:339
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/5/restore", [
                'restoreDirectory' => false,
                'restoreDatabase' => true,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/projects/site1/backups/5/restore')
            && $r['confirm'] === true
            && $r['exclude'] === ['files' => true]);

        Queue::assertPushed(WatchBackupTaskJob::class, fn (WatchBackupTaskJob $job): bool => $job->action === 'restore'
            && $job->taskId === 8
            && $job->finishedType === 'user.instance.backup.restore_finished');
    }

    /**
     * The restore answers its Engine task, so a caller (the MCP `backup_restore`)
     * can follow it with `task_get`.
     */
    public function test_restore_answers_the_backup_with_the_engine_task_it_started(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        // Engine: core/app/Http/Controllers/User/BackupController.php:211 -> BackupController::restore (202, the backup with its task)
        Http::fake([
            'engine.example.com/api/projects/site1/backups/5/restore' => Http::response(['data' => $this->engineBackup(5, [
                'async_status' => ['backup' => 'completed', 'restore' => 'pending', 'task_id' => 12],
            ])], 202),
            // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index (no restore of the project runs)
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/5/restore", ['restoreDirectory' => true, 'restoreDatabase' => true])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:169 (any 2xx shows the success alert)
            ->assertJsonPath('success', true)
            // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new: the task a caller follows with task_get)
            ->assertJsonPath('data.id', 5)
            // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new: the task a caller follows with task_get)
            ->assertJsonPath('data.task_id', 12)
            // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143 (new: the restore's state)
            ->assertJsonPath('data.async_status.restore', 'pending');
    }

    /**
     * A backup asked for with a database that holds none – taken while the
     * WordPress install had not created it yet – offers no database, and a
     * restore that asks for one is refused before the Engine restores the
     * files it has: with no filter the Engine would put back the placeholder
     * page over the installed site and report success.
     */
    public function test_restore_refuses_a_database_the_backup_does_not_hold(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $placeholderOnly = $this->engineBackup(5, ['size_bytes' => 4472, 'items' => [
            ['id' => 9, 'remote_path' => 'backups/site1/5/home.tar.gz', 'size_bytes' => 331, 'details' => ['type' => 'files', 'name' => 'home']],
            ['id' => 10, 'remote_path' => 'backups/site1/5/manifest.json', 'size_bytes' => 512, 'details' => ['type' => 'manifest', 'name' => 'manifest']],
        ]]);

        // No restore is faked: a restore call would fail as a stray request.
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $placeholderOnly]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => [$placeholderOnly]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:54 (directory, database)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups")
            ->assertOk()
            ->assertJsonPath('data.0.directory', true)
            ->assertJsonPath('data.0.database', false)
            ->assertJsonPath('data.0.parts.databases', []);

        foreach ([['restoreDirectory' => true, 'restoreDatabase' => true], ['restoreDirectory' => false, 'restoreDatabase' => true]] as $body) {
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
            $this->actingAs($user)
                ->putJson("/api/projects/{$application->id}/wordpress/backups/5/restore", $body)
                ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166 (the modal shows the error)
                ->assertJsonPath('errors.restoreDatabase.0', BackupService::NO_DATABASE_IN_BACKUP);
        }

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/backups/5/restore'));
    }

    /**
     * A restore of a part the backup does not hold is refused up front; the
     * Engine task would only fail with "No backup items match the restore filter".
     */
    public function test_restore_refuses_a_part_the_backup_was_not_asked_to_hold(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // No restore is faked: a restore call would fail as a stray request.
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5, [
                'contents' => ['files' => true, 'databases' => false],
                'items' => [['id' => 9, 'remote_path' => 'backups/site1/5/home.tar.gz', 'size_bytes' => 2048, 'details' => ['type' => 'files', 'name' => 'home']]],
            ])]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/6' => Http::response(['data' => $this->engineBackup(6, [
                'contents' => ['files' => false, 'databases' => true],
                'items' => [['id' => 10, 'remote_path' => 'backups/site1/6/database-site1_wp.sql.gz', 'size_bytes' => 1024, 'details' => ['type' => 'database', 'name' => 'site1_wp']]],
            ])]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/5/restore", ['restoreDatabase' => true])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166
            ->assertJsonPath('errors.restoreDatabase.0', BackupService::NO_DATABASE_IN_BACKUP);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/6/restore", ['restoreDirectory' => true])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166
            ->assertJsonPath('errors.restoreDirectory.0', BackupService::NO_FILES_IN_BACKUP);

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/restore'));
    }

    /**
     * The project is `active` on the Engine while the panel still installs
     * WordPress on it; a backup then would hold only the placeholder page, and
     * restoring it would wipe the site.
     */
    public function test_backup_and_restore_are_refused_while_the_panel_installs_wordpress(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $install = WordPressInstall::query()->create(['application_id' => $application->id, 'status' => WordPressInstall::IN_PROGRESS, 'params' => []]);

        // Nothing is faked: any Engine call would fail as a stray request.

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/CreateBackupModal.vue:230
            ->assertJsonPath('errors.0.0', BackupService::INSTALLATION_IN_PROGRESS);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/backups/5/restore", ['restoreDirectory' => true, 'restoreDatabase' => true])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:166
            ->assertJsonPath('errors.0.0', BackupService::INSTALLATION_IN_PROGRESS);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/backup'));

        // A failed install does not hold the backups back.
        $install->update(['status' => WordPressInstall::FAILED]);
        Queue::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
            'engine.example.com/api/backup-containers' => Http::response(['data' => [
                ['id' => 3, 'name' => 'local', 'driver' => 'local', 'location' => '/var/backups', 'has_credentials' => false, 'created_at' => '2026-10-01T00:00:00.000000Z', 'updated_at' => '2026-10-01T00:00:00.000000Z'],
            ]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => $this->engineBackup(5, [
                'async_status' => ['backup' => 'pending', 'source' => 'api', 'task_id' => 7],
            ])], 202),
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:56 -> index (the project has a database)
            'engine.example.com/api/projects/site1/mysql/databases' => Http::response(['data' => [['database' => 'site1_wp', 'size_bytes' => 0]]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true])
            ->assertOk();
    }

    public function test_delete_starts_the_engine_delete_and_watches_it(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
        // Engine: core/app/Http/Controllers/User/BackupController.php:268 -> BackupController::destroy (202)
        Http::fake([
            'engine.example.com/api/projects/site1/backups/5' => function ($request) {
                if ($request->method() === 'DELETE') {
                    return Http::response(['data' => $this->engineBackup(5, [
                        'async_status' => ['delete' => 'pending', 'task_id' => 9],
                    ])], 202);
                }

                // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
                return Http::response(['data' => $this->engineBackup(5)]);
            },
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:339
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/backups/5")
            ->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/projects/site1/backups/5'));

        Queue::assertPushed(WatchBackupTaskJob::class, fn (WatchBackupTaskJob $job): bool => $job->action === 'delete'
            && $job->taskId === 9
            && $job->failedType === 'user.instance.backup.delete_failed');
    }

    public function test_delete_refuses_a_backup_the_engine_is_still_writing(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
        // Engine: core/app/System/Project/Backup.php:66 -> saveBackupStatus('running') while the backup is written
        Http::fake(['engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5, [
            'async_status' => ['backup' => 'running'],
        ])])]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148
        // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/backups/5")
            ->assertStatus(422);

        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE');
    }

    public function test_delete_takes_a_running_backup_whose_task_the_engine_retired(): void
    {
        // A worker killed mid-backup leaves the row `running` after the Engine retired its task.
        $user = User::factory()->create();
        $application = $this->application($user);

        Queue::fake();
        Http::fake([
            // Engine: core/app/Lib/Task/TaskReconciler.php:193 -> retireWithoutVerdict (the task cancelled, the backup row left running)
            'engine.example.com/api/tasks/5*' => Http::response(['data' => ['id' => 5, 'status' => 'cancelled']]),
            'engine.example.com/api/projects/site1/backups/5' => function ($request) {
                if ($request->method() === 'DELETE') {
                    // Engine: core/app/Http/Controllers/User/BackupController.php:330 -> BackupController::destroy (202)
                    return Http::response(['data' => $this->engineBackup(5, [
                        'async_status' => ['delete' => 'pending', 'task_id' => 9],
                    ])], 202);
                }

                // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
                return Http::response(['data' => $this->engineBackup(5, [
                    'async_status' => ['backup' => 'running', 'backup_task_id' => 5, 'task_id' => 5],
                ])]);
            },
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148
        // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/backups/5")
            ->assertOk();

        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/projects/site1/backups/5'));
    }

    public function test_download_streams_the_engine_body_with_its_headers(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:302 -> BackupController::download
        Http::fake(['engine.example.com/api/projects/site1/backups/5/items/9/download' => Http::response('GZIP-BYTES', 200, [
            'Content-Type' => 'application/gzip',
            'Content-Length' => '10',
        ])]);

        // CA: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351 (the browser saves the stream)
        $response = $this->actingAs($user)
            ->get("/api/projects/{$application->id}/wordpress/backups/5/item/9/download");

        $response->assertOk();
        $this->assertSame('application/gzip', $response->headers->get('Content-Type'));
        $this->assertSame('GZIP-BYTES', $response->streamedContent());
    }

    public function test_download_passes_a_range_through_and_answers_the_engines_206(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:302 -> BackupController::download
        Http::fake(['engine.example.com/api/projects/site1/backups/5/items/9/download' => Http::response('0123456789', 206, [
            'Content-Type' => 'application/gzip',
            'Content-Length' => '10',
            'Content-Range' => 'bytes 0-9/83752334',
            'Accept-Ranges' => 'bytes',
        ])]);

        // CA: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351 (the browser saves the stream)
        $response = $this->actingAs($user)
            ->get("/api/projects/{$application->id}/wordpress/backups/5/item/9/download", ['Range' => 'bytes=0-9']);

        $response->assertStatus(206);
        $this->assertSame('bytes 0-9/83752334', $response->headers->get('Content-Range'));
        $this->assertSame('0123456789', $response->streamedContent());
        Http::assertSent(fn (HttpRequest $r): bool => $r->header('Range') === ['bytes=0-9']);
    }

    public function test_download_of_a_range_past_the_end_answers_416_with_the_items_size(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:302 -> BackupController::download
        Http::fake(['engine.example.com/api/projects/site1/backups/5/items/9/download' => Http::response(
            ['message' => 'The requested range is not satisfiable: the item has 83752334 bytes.'],
            416,
            ['Content-Range' => 'bytes */83752334', 'Accept-Ranges' => 'bytes'],
        )]);

        // CA: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351 (the browser saves the stream)
        $response = $this->actingAs($user)
            ->get("/api/projects/{$application->id}/wordpress/backups/5/item/9/download", ['Range' => 'bytes=999999999-']);

        $response->assertStatus(416);
        $this->assertSame('bytes */83752334', $response->headers->get('Content-Range'));
        $this->assertSame('bytes', $response->headers->get('Accept-Ranges'));
        Http::assertSent(fn (HttpRequest $r): bool => $r->header('Range') === ['bytes=999999999-']);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function downloadNameProvider(): array
    {
        return [
            'files archive' => [['Content-Disposition' => 'attachment; filename=site1-backup-5-home.tar.gz'], 'site1-backup-5-home.tar.gz'],
            'database dump' => [['Content-Disposition' => 'attachment; filename="site1-backup-5-database-site1_wp.sql.gz"'], 'site1-backup-5-database-site1_wp.sql.gz'],
            'manifest' => [['Content-Disposition' => "attachment; filename=site1-backup-5-manifest.json; filename*=utf-8''site1-backup-5-manifest.json"], 'site1-backup-5-manifest.json'],
            'no directory part' => [['Content-Disposition' => 'attachment; filename="../../etc/passwd"'], 'passwd'],
            'engine names none' => [[], 'backup-5-item-9'],
        ];
    }

    /**
     * @param  array<string, string>  $engineHeaders
     */
    #[DataProvider('downloadNameProvider')]
    public function test_download_keeps_the_engine_file_name(array $engineHeaders, string $expected): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:302 -> BackupController::download
        Http::fake(['engine.example.com/api/projects/site1/backups/5/items/9/download' => Http::response('BYTES', 200, [
            'Content-Type' => 'application/octet-stream',
            ...$engineHeaders,
        ])]);

        // CA: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351
        // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351 (the browser saves the stream)
        $response = $this->actingAs($user)
            ->get("/api/projects/{$application->id}/wordpress/backups/5/item/9/download");

        $response->assertOk();
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertSame($expected, HeaderUtils::combine(HeaderUtils::split($disposition, ';='))['filename']);
    }

    public function test_automatic_backup_defaults_a_project_without_a_schedule_to_the_panel_default(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:32 -> BackupScheduleController::show
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => null]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:43
        // The switch stays off (`never`); the time is the Settings default hour and the project's own minute, so the
        // dialog opens at the schedule the sweep would create instead of midnight.
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/automatic-backup")
            ->assertOk()
            ->assertJsonPath('data.frequency', 'never')
            ->assertJsonPath('data.cron_hour', '3')
            ->assertJsonPath('data.cron_minute', (string) (crc32('site1') % 60));
    }

    public function test_automatic_backup_maps_the_engine_schedule_to_the_old_frequency(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:32 -> BackupScheduleController::show
        // Engine: core/app/Http/Resources/BackupScheduleResource.php:10 -> BackupScheduleResource::toArray
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => [
            'container_id' => 3,
            'cron' => '30 3 * * 2',
            'keep_last' => 7,
            'files' => true,
            'databases' => true,
            'enabled' => true,
            'next_run_at' => '2026-10-11T03:30:00.000000Z',
            'last_run_at' => null,
            'last_backup_id' => null,
            'last_error' => null,
        ]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:43
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/automatic-backup")
            ->assertOk()
            ->assertJsonPath('data.frequency', 'weekly')
            ->assertJsonPath('data.cron_hour', '3')
            ->assertJsonPath('data.cron_minute', '30')
            ->assertJsonPath('data.cron_day_of_week', '2');
    }

    public function test_automatic_backup_reports_whether_a_store_is_configured(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:32 -> BackupScheduleController::show
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => null]),
        ]);
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/automatic-backup.ts:130 (store_configured; Phase 4)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/automatic-backup")
            ->assertOk()
            ->assertJsonPath('data.store_configured', true);
    }

    public function test_automatic_backup_reports_no_store_when_the_engine_has_no_container(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:32 -> BackupScheduleController::show
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => []]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => null]),
        ]);
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/automatic-backup.ts:130 (store_configured; Phase 4)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/automatic-backup")
            ->assertOk()
            ->assertJsonPath('data.store_configured', false);
    }

    public function test_automatic_backup_omits_store_configured_when_the_container_list_fails(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:32 -> BackupScheduleController::show
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['message' => 'boom'], 500),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => null]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:43
        $response = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/automatic-backup")
            ->assertOk()
            ->assertJsonPath('data.frequency', 'never');
        $this->assertArrayNotHasKey('store_configured', $response->json('data'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function storedSchedules(): array
    {
        return [
            'daily' => ['7 5 * * *'],
            'weekly' => ['30 3 * * 2'],
            'monthly' => ['0 4 15 * *'],
            'custom' => ['*/15 2 1 * 1'],
            'hourly' => ['34 * * * *'],
            'weekdays' => ['0 3 * * 1-5'],
            'one month of the year' => ['0 4 15 6 *'],
        ];
    }

    #[DataProvider('storedSchedules')]
    public function test_the_automatic_backup_the_get_answers_saves_again_unchanged(string $cron): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:32 -> BackupScheduleController::show
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:67 -> BackupScheduleController::update
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => [
                'container_id' => 3, 'cron' => $cron, 'keep_last' => 7, 'files' => true, 'databases' => true, 'enabled' => true,
                'next_run_at' => null, 'last_run_at' => null, 'last_backup_id' => null, 'last_error' => null,
            ]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        $settings = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/automatic-backup")
            ->assertOk()
            ->json('data');

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:339
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", $settings)
            ->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/api/projects/site1/backup-schedule')
            && $r['cron'] === $cron);
    }

    public function test_a_day_of_the_automatic_backup_is_a_star_or_a_number_in_range(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:101
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'weekly', 'cron_hour' => 1, 'cron_minute' => 0, 'cron_day_of_week' => 'monday', 'cron_day_of_month' => 32,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.cron_day_of_week', ['The cron day of week field must be an integer.'])
            ->assertJsonPath('errors.cron_day_of_month', ['The cron day of month field must be between 1 and 31.']);
    }

    public function test_a_boolean_is_no_time_or_day_of_the_automatic_backup(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:101
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'weekly', 'cron_hour' => true, 'cron_minute' => false, 'cron_day_of_week' => true, 'cron_day_of_month' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.cron_hour', ['The cron hour field must be an integer.'])
            ->assertJsonPath('errors.cron_minute', ['The cron minute field must be an integer.'])
            ->assertJsonPath('errors.cron_day_of_week', ['The cron day of week field must be an integer.'])
            ->assertJsonPath('errors.cron_day_of_month', ['The cron day of month field must be an integer.']);
        Http::assertNothingSent();
    }

    /**
     * A cron may name Sunday `7`; it is answered as `0`, which the dialog's PUT
     * accepts ("must be between 0 and 6"), so the schedule saves again unchanged.
     */
    public function test_a_sunday_written_as_7_is_answered_as_0_and_saves_again(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:32 -> BackupScheduleController::show
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:67 -> BackupScheduleController::update
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => [
                'container_id' => 3, 'cron' => '0 23 * * 7', 'keep_last' => 7, 'files' => true, 'databases' => true, 'enabled' => true,
                'next_run_at' => null, 'last_run_at' => null, 'last_backup_id' => null, 'last_error' => null,
            ]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:43
        $settings = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/automatic-backup")
            ->assertOk()
            ->assertJsonPath('data.frequency', 'weekly')
            ->assertJsonPath('data.cron_day_of_week', '0')
            ->json('data');

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:339
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", $settings)
            ->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/api/projects/site1/backup-schedule')
            && $r['cron'] === '0 23 * * 0');
    }

    public function test_update_automatic_backup_builds_the_engine_cron(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:67 -> BackupScheduleController::update
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsModal.vue:339
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'daily',
                'cron_hour' => 4,
                'cron_minute' => 15,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/api/projects/site1/backup-schedule')
            && $r['container'] === '3'
            && $r['cron'] === '15 4 * * *');
    }

    /**
     * With `custom` the route takes the cron expression in `cron_frequency` (the old
     * AutomaticBackupController::update did the same); a frequency word there is not a cron and is refused
     * without an Engine call. The user API document says so (UserApiDocumentTest).
     */
    public function test_a_custom_automatic_backup_takes_a_cron_expression_not_a_word(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:67 -> BackupScheduleController::update
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            'engine.example.com/api/projects/site1/backup-schedule' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:101
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'custom', 'cron_frequency' => 'daily', 'cron_hour' => 17, 'cron_minute' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', BackupService::INVALID_FREQUENCY);
        Http::assertNotSent(fn ($r) => $r->method() === 'PUT');

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", [
                'frequency' => 'custom', 'cron_frequency' => '30 2 * * 1-5',
            ])
            ->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/api/projects/site1/backup-schedule')
            && $r['cron'] === '30 2 * * 1-5');
    }

    public function test_update_automatic_backup_never_removes_the_schedule(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:102 -> BackupScheduleController::destroy
        Http::fake(['engine.example.com/api/projects/site1/backup-schedule' => Http::response('', 204)]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", ['frequency' => 'never'])
            ->assertOk();

        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/projects/site1/backup-schedule'));
    }

    public function test_backup_routes_require_authentication(): void
    {
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        $this->getJson('/api/projects/1/wordpress/backups')->assertUnauthorized();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->postJson('/api/projects/1/wordpress/backups')->assertUnauthorized();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->putJson('/api/projects/1/wordpress/backups/5/restore')->assertUnauthorized();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148
        $this->deleteJson('/api/projects/1/wordpress/backups/5')->assertUnauthorized();
        // CA: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351
        $this->getJson('/api/projects/1/wordpress/backups/5/item/9/download')->assertUnauthorized();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        $this->getJson('/api/projects/1/wordpress/automatic-backup')->assertUnauthorized();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        $this->putJson('/api/projects/1/wordpress/automatic-backup')->assertUnauthorized();
    }

    public function test_backup_writes_keep_the_old_wordpress_privileges(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->denyPrivilege('wordpress.manage_backups');

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/backups", ['backupDirectory' => true])->assertForbidden();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/backups/5/restore")->assertForbidden();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/wordpress/backups/5")->assertForbidden();
        // CA: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/backups/5/item/9/download")->assertForbidden();

        $this->denyPrivilege('wordpress.manage_auto_backup');
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:110
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/automatic-backup", ['frequency' => 'never'])->assertForbidden();
    }

    public function test_backup_routes_answer_503_when_the_engine_connection_fails(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake(['engine.example.com/*' => fn () => throw new ConnectionException('Engine down')]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:58
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/backups")->assertStatus(503);
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:95
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/automatic-backup")->assertStatus(503);
    }

    public function test_a_download_the_store_refused_does_not_name_the_store_to_a_client(): void
    {
        $this->app->instance(CommunityPanel::class, new class implements CommunityPanel
        {
            public function active(): bool
            {
                return false;
            }
        });
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/BackupController.php:302 -> BackupController::download, its store is unreachable
        Http::fake(['engine.example.com/api/projects/site1/backups/5/items/9/download' => Http::response([
            'message' => "The backup storage could not be read for 'site1/5': Unable to connect to host nas.internal at port 2222.",
        ], 503)]);

        // CA: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/backups/5/item/9/download")
            ->assertStatus(502)
            // CA reads: src/frontend/client-area/src/views/projects/project/backups/backup-actions.ts:351 (message)
            ->assertExactJson(['message' => EngineText::BACKUP_STORE_FAILED]);
    }
}
