<?php

namespace Tests\Feature\ClientArea\Projects;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\Application\WatchRestoreIntoJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ProjectFromBackupService;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * "Create from backup" in the new-site wizard: GET /backups/restorable and
 * POST /projects/from-backup (old `backup.restorable` and the `backup`
 * install type of `instance.install`).
 *
 * Contract:
 *  - The wizard lists the backups (`data[]`: `id`, `instance_id`, `domain`,
 *    `name`, `instance_deleted`, `created_at`, `size`, `type`, `note`), then
 *    posts `{service_id, instance_id, backup_id, domain}` and follows the
 *    answered project (`data.id`) until `user.instance.installation_finished|failed`.
 *  - Engine: `POST /projects/{u}/backups/{id}/restore-into` (2.4.0) creates
 *    the project at the 202 and restores in a task; only a container
 *    project's backup holding no database besides `<prefix>app` is taken,
 *    unless the Engine lists `backup_restore_into_classic` (2.4.1), which
 *    takes PHP hosting and multi-database backups too.
 */
class ProjectFromBackupTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function container(User $user, string $username = 'site1'): Application
    {
        return $this->syncedApplication($user, $username, ['details' => ['template' => 'dind', 'mysql_prefix' => "{$username}_"]]);
    }

    /**
     * One `GET backups` row (Engine `BackupResource`) of a full backup of a
     * container project with its application database.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function engineBackup(int $id = 5, string $username = 'site1', array $overrides = []): array
    {
        // Engine: core/app/Http/Resources/BackupResource.php:12 -> BackupResource::toArray
        return array_merge([
            'id' => $id,
            'username' => $username,
            'container_id' => 1,
            'kind' => 'manual',
            'note' => 'Before the move',
            'contents' => ['files' => true, 'databases' => true],
            'async_status' => ['backup' => 'completed', 'source' => 'api'],
            'error' => null,
            'size_bytes' => 3072,
            'created_at' => '2026-11-20T10:00:00+00:00',
            'updated_at' => '2026-11-20T10:05:00+00:00',
            'items' => [
                // Engine: core/app/Http/Resources/BackupItemResource.php:12 -> BackupItemResource::toArray
                ['id' => 9, 'remote_path' => "backups/{$username}/{$id}/files.tar.gz", 'size_bytes' => 2048, 'details' => ['type' => 'files', 'name' => 'files']],
                ['id' => 10, 'remote_path' => "backups/{$username}/{$id}/database-{$username}_app.sql.gz", 'size_bytes' => 1024, 'details' => ['type' => 'database', 'name' => "{$username}_app"]],
            ],
        ], $overrides);
    }

    public function test_the_list_holds_the_full_backups_of_container_projects_only(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['details' => ['template' => 'dind', 'mysql_prefix' => 'site1_']]),
            // A classic (WordPress) project: its backups are never asked for.
            $this->engineProject(11, 'wp1'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $source = Application::query()->where('engine_username', 'site1')->firstOrFail();

        // Engine: core/app/Http/Controllers/User/BackupController.php:49 -> BackupController::index
        Http::fake(['engine.example.com/api/projects/site1/backups' => Http::response(['data' => [
            $this->engineBackup(7, 'site1', ['kind' => 'scheduled', 'created_at' => '2026-11-21T10:00:00+00:00']),
            $this->engineBackup(5),
            // Only the files: not a full backup.
            $this->engineBackup(4, 'site1', ['contents' => ['files' => true, 'databases' => false]]),
            // Still running.
            $this->engineBackup(3, 'site1', ['async_status' => ['backup' => 'running']]),
            // A database besides the application's.
            $this->engineBackup(2, 'site1', ['items' => [
                ['id' => 1, 'remote_path' => 'f', 'size_bytes' => 1, 'details' => ['type' => 'files', 'name' => 'files']],
                ['id' => 2, 'remote_path' => 'd', 'size_bytes' => 1, 'details' => ['type' => 'database', 'name' => 'site1_shop']],
            ]]),
        ]])]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:197 (a new route with no legacy caller: the wizard's backup list; the closest legacy call reads a project's backups)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:197
        $this->actingAs($user)
            ->getJson('/api/backups/restorable')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 7)
            ->assertJsonPath('data.0.type', 'automatic')
            ->assertJsonPath('data.1.id', 5)
            ->assertJsonPath('data.1.instance_id', $source->id)
            ->assertJsonPath('data.1.domain', 'site1.example.com')
            ->assertJsonPath('data.1.instance_deleted', false)
            ->assertJsonPath('data.1.size', 3072)
            ->assertJsonPath('data.1.type', 'manual')
            ->assertJsonPath('data.1.note', 'Before the move');
    }

    public function test_a_server_that_does_not_answer_is_not_waited_for_once_per_project(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => array_map(
            fn (int $i): array => $this->engineProject($i, "site{$i}", ['details' => ['template' => 'dind', 'mysql_prefix' => "site{$i}_"]]),
            range(1, 30),
        )])]);
        app(ApplicationSynchronizer::class)->sync(EngineConnection::DEFAULT_ID);
        $asked = 0;
        Http::fake(['engine.example.com/api/projects/*/backups' => function () use (&$asked): never {
            $asked++;
            throw new ConnectionException('Connection timed out');
        }]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:197 (a new route with no legacy caller: the wizard's backup list)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:197
        $this->actingAs($user)->getJson('/api/backups/restorable')->assertOk()->assertJsonPath('data', []);

        $this->assertGreaterThan(0, $asked);
        $this->assertLessThan(10, $asked);
    }

    public function test_the_service_offers_it_in_the_free_edition(): void
    {
        $user = User::factory()->create();
        $this->container($user);

        // CA: src/frontend/client-area/src/views/account/services/services.api.ts:8
        // CA reads: src/frontend/client-area/src/views/account/services/services.types.ts:17 (getActiveServices; the plan setting is new)
        $this->actingAs($user)
            ->getJson('/api/services')
            ->assertOk()
            ->assertJsonPath('data.0.plan_settings.create_instance_from_backup_enabled', true);
    }

    public function test_create_restores_the_backup_into_a_new_project_and_follows_it(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $source = $this->container($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:135 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:264 -> BackupController::restoreInto (202, UserResource + task_id)
            'engine.example.com/api/projects/site1/backups/5/restore-into' => Http::response([
                'data' => $this->engineProject(12, 'shop', ['domain' => 'shop.example.org', 'status' => 'pending', 'details' => ['template' => 'dind', 'async_status' => ['restore' => 'pending']]]),
                'task_id' => 77,
            ], 202),
        ]);
        // The answer presents the new project, whose deploy history is read.
        $this->fakeEngineDeploys('shop');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:163 (response.data.data: the instance the progress follows)
        $response = $this->actingAs($user)
            ->postJson('/api/projects/from-backup', [
                'service_id' => VirtualService::ID,
                'instance_id' => $source->id,
                'backup_id' => 5,
                'domain' => 'shop.example.org',
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.domain', 'shop.example.org');

        $created = Application::query()->where('engine_username', 'shop')->firstOrFail();
        $this->assertSame($created->id, $response->json('data.id'));
        $this->assertSame('pending', $created->status);
        $this->assertNotNull($created->panel_created_at);

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/projects/site1/backups/5/restore-into')
            && $request->method() === 'POST'
            && $request->data() === ['new_username' => 'shop', 'domain' => 'shop.example.org']);
        Queue::assertPushed(WatchRestoreIntoJob::class, static fn (WatchRestoreIntoJob $job): bool => $job->applicationId === $created->id);
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function refusedNames(): array
    {
        return [
            // Engine: core/app/Lib/Project/ProjectCreator.php:639 -> ProblemException::one($nameField, 'name_taken', …)
            'taken' => [['message' => 'The name is taken.', 'errors' => ['new_username' => ['The name is taken.']], 'problems' => [['field' => 'new_username', 'code' => 'name_taken', 'message' => 'The name is taken.']]], 422],
            // Engine: core/app/Exceptions/ProjectBusyException.php:93 -> deleting (409 `project_busy`, thrown by Lib/Project/NameBeingDeleted.php)
            'still being deleted' => [['message' => "Project 'shop' is being deleted. Wait for it to finish.", 'problems' => [['code' => 'project_busy']]], 409],
        ];
    }

    /**
     * @param  array<string, mixed>  $refusal
     */
    #[DataProvider('refusedNames')]
    public function test_a_refused_name_is_tried_again_with_a_suffix(array $refusal, int $status): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $source = $this->container($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:135 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)]),
            'engine.example.com/api/projects/site1/backups/5/restore-into' => Http::sequence()
                // Engine: core/app/Lib/Project/ProjectCreator.php:639 -> a refusal of the name, from refusedNames()
                ->push($refusal, $status)
                // Engine: core/app/Http/Controllers/User/BackupController.php:264 -> BackupController::restoreInto (202, UserResource + task_id)
                ->push(['data' => $this->engineProject(12, 'shop1234', ['domain' => 'shop.example.org', 'status' => 'pending']), 'task_id' => 78], 202),
        ]);
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39 -> index (the answer presents the new project)
        Http::fake(['engine.example.com/api/projects/shop*/deploys' => Http::response(['data' => []])]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        $this->actingAs($user)->postJson('/api/projects/from-backup', [
            'service_id' => VirtualService::ID,
            'instance_id' => $source->id,
            'backup_id' => 5,
            'domain' => 'shop.example.org',
        ])->assertStatus(202);

        $this->assertTrue(Application::query()->where('engine_username', 'shop1234')->exists());
        $names = [];
        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), '/restore-into')) {
                $names[] = $request->data()['new_username'] ?? null;
            }
        }
        $this->assertCount(2, $names);
        $this->assertSame('shop', $names[0]);
        $this->assertMatchesRegularExpression('/^shop\d{4}$/', (string) $names[1]);
    }

    public function test_a_php_hosting_project_backup_is_refused_with_the_reason(): void
    {
        $user = User::factory()->create();
        $classic = $this->syncedApplication($user, 'wp1');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the alert shows the error message)
        $this->actingAs($user)->postJson('/api/projects/from-backup', [
            'service_id' => VirtualService::ID,
            'instance_id' => $classic->id,
            'backup_id' => 5,
            'domain' => 'shop.example.org',
        ])->assertStatus(422)->assertJsonPath('errors.backup_id.0', ProjectFromBackupService::CONTAINER_ONLY);

        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/backups/'));
    }

    public function test_a_backup_with_another_database_or_only_files_is_refused(): void
    {
        $user = User::factory()->create();
        $source = $this->container($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:135 -> BackupController::show
        Http::fake(['engine.example.com/api/projects/site1/backups/5' => Http::sequence()
            ->push(['data' => $this->engineBackup(5, 'site1', ['items' => [
                ['id' => 1, 'remote_path' => 'f', 'size_bytes' => 1, 'details' => ['type' => 'files', 'name' => 'files']],
                ['id' => 2, 'remote_path' => 'd', 'size_bytes' => 1, 'details' => ['type' => 'database', 'name' => 'site1_shop']],
            ]])])
            ->push(['data' => $this->engineBackup(5, 'site1', ['contents' => ['files' => true, 'databases' => false]])]),
        ]);

        $body = ['service_id' => VirtualService::ID, 'instance_id' => $source->id, 'backup_id' => 5, 'domain' => 'shop.example.org'];
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the alert shows the error message)
        $this->actingAs($user)->postJson('/api/projects/from-backup', $body)
            ->assertStatus(422)->assertJsonPath('errors.backup_id.0', ProjectFromBackupService::OTHER_DATABASES);
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the alert shows the error message)
        $this->actingAs($user)->postJson('/api/projects/from-backup', $body)
            ->assertStatus(422)->assertJsonPath('errors.backup_id.0', ProjectFromBackupService::FULL_BACKUP_ONLY);

        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/restore-into'));
        $this->assertSame(1, Application::query()->count());
    }

    /**
     * A backup deleted after the wizard listed it is refused with that reason,
     * not as a backup that cannot be used at all.
     */
    public function test_a_backup_deleted_since_the_list_is_refused_with_the_reason(): void
    {
        $user = User::factory()->create();
        $source = $this->container($user);

        // Engine: core/app/Http/Controllers/User/BackupController.php:135 -> BackupController::show (the backup is gone)
        Http::fake(['engine.example.com/api/projects/site1/backups/5' => Http::response(['message' => 'Not Found'], 404)]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the alert shows the error message)
        $this->actingAs($user)->postJson('/api/projects/from-backup', [
            'service_id' => VirtualService::ID,
            'instance_id' => $source->id,
            'backup_id' => 5,
            'domain' => 'shop.example.org',
        ])->assertStatus(422)->assertJsonPath('errors.backup_id.0', 'The selected backup no longer exists: it may have been deleted. Choose another backup.');

        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/restore-into'));
        $this->assertSame(1, Application::query()->count());
    }

    public function test_an_engine_that_restores_php_hosting_backups_lists_and_takes_them(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['details' => ['template' => 'dind', 'mysql_prefix' => 'site1_']]),
            $this->engineProject(11, 'wp1', ['details' => ['mysql_prefix' => 'wp1_']]),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $wordpress = Application::query()->where('engine_username', 'wp1')->firstOrFail();
        // Engine: core/app/Lib/Host/ApiFeatures.php:36 (`backup_restore_into_classic`)
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), ['features' => [EngineFeatures::BACKUP_RESTORE_INTO_CLASSIC], 'version' => '2.4.1']);

        $wordpressBackup = $this->engineBackup(8, 'wp1', ['created_at' => '2026-11-22T10:00:00+00:00', 'items' => [
            ['id' => 1, 'remote_path' => 'f', 'size_bytes' => 1, 'details' => ['type' => 'files', 'name' => 'files']],
            ['id' => 2, 'remote_path' => 'd', 'size_bytes' => 1, 'details' => ['type' => 'database', 'name' => 'wp1_wp']],
        ]]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:49 -> BackupController::index
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => [
                // A database besides the application's: restored too.
                $this->engineBackup(2, 'site1', ['items' => [
                    ['id' => 1, 'remote_path' => 'f', 'size_bytes' => 1, 'details' => ['type' => 'files', 'name' => 'files']],
                    ['id' => 2, 'remote_path' => 'd', 'size_bytes' => 1, 'details' => ['type' => 'database', 'name' => 'site1_shop']],
                ]]),
            ]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:49 -> BackupController::index
            'engine.example.com/api/projects/wp1/backups' => Http::response(['data' => [$wordpressBackup]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:135 -> BackupController::show
            'engine.example.com/api/projects/wp1/backups/8' => Http::response(['data' => $wordpressBackup]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:291 -> BackupController::restoreInto (202; the new project is of the source's kind)
            'engine.example.com/api/projects/wp1/backups/8/restore-into' => Http::response([
                'data' => $this->engineProject(12, 'blog', ['domain' => 'blog.example.org', 'status' => 'pending']),
                'task_id' => 80,
            ], 202),
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39 -> index (the answer presents the new project)
            'engine.example.com/api/projects/blog/deploys' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:197 (a new route with no legacy caller: the wizard's backup list; the closest legacy call reads a project's backups)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:197
        $this->actingAs($user)->getJson('/api/backups/restorable')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 8)
            ->assertJsonPath('data.0.instance_id', $wordpress->id)
            ->assertJsonPath('data.1.id', 2);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        $this->actingAs($user)->postJson('/api/projects/from-backup', [
            'service_id' => VirtualService::ID,
            'instance_id' => $wordpress->id,
            'backup_id' => 8,
            'domain' => 'blog.example.org',
        ])->assertStatus(202);

        $this->assertSame('pending', Application::query()->where('engine_username', 'blog')->value('status'));
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/projects/wp1/backups/8/restore-into')
            && $request->data() === ['new_username' => 'blog', 'domain' => 'blog.example.org']);
    }

    public function test_the_engine_refusals_of_restore_into_read_as_the_panel_says_them(): void
    {
        $user = User::factory()->create();
        $source = $this->container($user);
        // Engine: core/app/Lib/Host/ApiFeatures.php:36 (`backup_restore_into_classic`)
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), ['features' => [EngineFeatures::BACKUP_RESTORE_INTO_CLASSIC], 'version' => '2.4.1']);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:135 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)]),
            'engine.example.com/api/projects/site1/backups/5/restore-into' => Http::sequence()
                // Engine: core/app/System/Project/Backup/RestoredDatabases.php:42 -> 409 `database_exists` on new_username
                ->push(['message' => 'The database shop_app exists.', 'problems' => [['field' => 'new_username', 'code' => 'database_exists', 'message' => 'The database shop_app exists.']]], 409)
                // Engine: core/app/System/Project/Backup/RestoredDatabases.php:37 -> 422 `restore_into_database_unsupported`
                ->push(['message' => 'The user cannot be carried.', 'errors' => ['backup' => ['The user cannot be carried.']], 'problems' => [['field' => 'backup', 'code' => 'restore_into_database_unsupported', 'message' => 'The user cannot be carried.']]], 422),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the alert shows the error message)
        $this->actingAs($user)->postJson('/api/projects/from-backup', [
            'service_id' => VirtualService::ID,
            'instance_id' => $source->id,
            'backup_id' => 5,
            'domain' => 'shop.example.org',
        ])->assertStatus(422)->assertJsonPath('errors.backup_id.0', ProjectFromBackupService::DATABASE_UNSUPPORTED);

        // The taken database name was tried again under another name.
        $names = [];
        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), '/restore-into')) {
                $names[] = $request->data()['new_username'] ?? null;
            }
        }
        $this->assertCount(2, $names);
        $this->assertMatchesRegularExpression('/^shop\d{4}$/', (string) $names[1]);
    }

    public function test_a_backup_with_postgresql_databases_is_refused_with_the_panels_words(): void
    {
        $user = User::factory()->create();
        $source = $this->container($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:135 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)]),
            // Engine: core/app/System/Project/Backup/PgsqlNotCarried.php:24 -> 422 `restore_into_pgsql_unsupported` on `backup`, before anything is created
            'engine.example.com/api/projects/site1/backups/5/restore-into' => Http::response(['message' => 'This backup holds PostgreSQL databases (site1_shop), which are restored only into the project they were taken of.', 'errors' => ['backup' => ['This backup holds PostgreSQL databases (site1_shop).']], 'problems' => [['field' => 'backup', 'code' => 'restore_into_pgsql_unsupported', 'message' => 'This backup holds PostgreSQL databases (site1_shop).']]], 422),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the alert shows the error message)
        $this->actingAs($user)->postJson('/api/projects/from-backup', [
            'service_id' => VirtualService::ID,
            'instance_id' => $source->id,
            'backup_id' => 5,
            'domain' => 'shop.example.org',
        ])->assertStatus(422)->assertJsonPath('errors.backup_id.0', EngineText::PGSQL_BACKUP);

        // Not a taken name: asked once.
        $this->assertCount(1, Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/restore-into')));
        $this->assertSame(0, Application::query()->where('engine_username', '!=', 'site1')->count());
    }

    public function test_an_engine_without_restore_into_is_refused_with_a_clear_message(): void
    {
        $user = User::factory()->create();
        $source = $this->container($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:135 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $this->engineBackup(5)]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:264 (an Engine before 2.4.0 has no such action, so its router answers 404)
            'engine.example.com/api/projects/site1/backups/5/restore-into' => Http::response(['message' => 'Not Found'], 404),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the alert shows the error message)
        $this->actingAs($user)->postJson('/api/projects/from-backup', [
            'service_id' => VirtualService::ID,
            'instance_id' => $source->id,
            'backup_id' => 5,
            'domain' => 'shop.example.org',
        ])->assertStatus(422)->assertJsonPath('errors.backup_id.0', ProjectFromBackupService::ENGINE_UNSUPPORTED);
    }

    public function test_the_watcher_tells_the_client_area_when_the_restore_ends(): void
    {
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $this->container($user);
        $created = Application::query()->create(['engine_id' => 1, 'engine_username' => 'shop', 'domain' => 'shop.example.org', 'status' => 'pending']);

        // Engine: core/app/Http/Controllers/UserController.php:1034 -> UserController::show (the restored project's UserResource)
        Http::fake(['engine.example.com/api/projects/shop' => Http::sequence()
            // Engine: core/app/Lib/Project/ProjectRestore.php:164 -> createTarget marks the restore pending
            ->push(['data' => $this->engineProject(12, 'shop', ['status' => 'pending', 'details' => ['async_status' => ['restore' => 'pending']]])])
            // Engine: core/app/Lib/Project/ProjectRestore.php:230 -> markRestored
            ->push(['data' => $this->engineProject(12, 'shop', ['domain' => 'shop.example.org', 'details' => ['template' => 'dind', 'async_status' => ['restore' => 'completed']]])]),
        ]);

        Queue::fake();
        (new WatchRestoreIntoJob($created->id))->handle(app(\PanelAlpha\ClientArea\Sync\ApplicationSynchronizer::class));
        Queue::assertPushed(WatchRestoreIntoJob::class);
        Event::assertNotDispatched(ClientAreaNotificationRequested::class);

        (new WatchRestoreIntoJob($created->id, now()->getTimestamp()))->handle(app(\PanelAlpha\ClientArea\Sync\ApplicationSynchronizer::class));
        Event::assertDispatched(ClientAreaNotificationRequested::class, static fn (ClientAreaNotificationRequested $event): bool => $event->type === WatchRestoreIntoJob::FINISHED_TYPE
            && $event->application->id === $created->id);
        $this->assertSame('active', $created->fresh()?->status);
    }

    public function test_the_watcher_reports_a_failed_restore_and_keeps_the_project(): void
    {
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $this->container($user);
        $created = Application::query()->create(['engine_id' => 1, 'engine_username' => 'shop', 'domain' => 'shop.example.org', 'status' => 'pending']);

        // Engine: core/app/Lib/Project/ProjectRestore.php:222 -> markFailed (the project stays, with its error)
        Http::fake(['engine.example.com/api/projects/shop' => Http::response(['data' => $this->engineProject(12, 'shop', [
            'details' => ['async_status' => ['restore' => 'failed'], 'error' => 'Failed to start the restored application.'],
        ])])]);

        (new WatchRestoreIntoJob($created->id, now()->getTimestamp()))->handle(app(\PanelAlpha\ClientArea\Sync\ApplicationSynchronizer::class));

        Event::assertDispatched(ClientAreaNotificationRequested::class, static fn (ClientAreaNotificationRequested $event): bool => $event->type === WatchRestoreIntoJob::FAILED_TYPE
            && $event->message === 'Failed to start the restored application.');
        $this->assertNotNull($created->fresh());
    }
}
