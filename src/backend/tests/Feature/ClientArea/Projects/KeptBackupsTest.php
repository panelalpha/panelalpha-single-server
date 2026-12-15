<?php

namespace Tests\Feature\ClientArea\Projects;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Access\NoCommunityPanel;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\Application\WatchRestoreIntoJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\KeptBackup;
use PanelAlpha\ClientArea\Projects\KeptBackups;
use PanelAlpha\ClientArea\Projects\ProjectFromBackupService;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The backups of deleted projects. Only an administrator restores or deletes one, in the Admin Area,
 * so Community (no Admin Area) keeps none. With an Admin Area ({@see self::adminPanel()}) a delete keeps
 * them where the Engine can (2.4.1 `backup_keep_on_delete`, 2.5.0 `backup_kept_restore_into`) and the
 * panel records them. A record goes when the Engine's kept list no longer holds its backup; one the
 * Engine can no longer read is marked not restorable.
 */
class KeptBackupsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** A panel with an Admin Area, where an administrator can restore a kept backup. */
    private function adminPanel(): void
    {
        $this->app->instance(CommunityPanel::class, new NoCommunityPanel);
    }

    /**
     * @param  list<string>  $features
     */
    private function engineFeatures(array $features, string $version = '2.4.1'): void
    {
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), ['features' => $features, 'version' => $version]);
    }

    /** An Engine 2.5.0: it keeps a deleted project's backups and makes a project from them. */
    private function keepingEngine(): void
    {
        $this->engineFeatures([EngineFeatures::BACKUP_KEEP_ON_DELETE, EngineFeatures::KEPT_BACKUP_RESTORE_INTO], '2.5.0');
    }

    /**
     * One kept backup as `GET /backups/kept` lists it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function keptBackup(int $id, string $username = 'site1', array $overrides = []): array
    {
        // Engine: core/app/Http/Resources/KeptBackupResource.php:16 -> KeptBackupResource::toArray (BackupResource + project_*)
        return array_merge([
            'id' => $id,
            'username' => $username,
            'container_id' => 1,
            'kind' => 'manual',
            'note' => 'Before the move',
            'contents' => ['files' => true, 'databases' => true],
            'async_status' => ['backup' => 'completed'],
            'error' => null,
            'size_bytes' => 3072,
            'created_at' => '2026-11-20T10:00:00+00:00',
            'updated_at' => '2026-11-20T10:05:00+00:00',
            'project_username' => $username,
            'project_deleted_at' => '2026-11-30T10:00:00+00:00',
            'project_kind' => 'container',
            'expires_at' => '2026-12-30T10:00:00+00:00',
        ], $overrides);
    }

    private function deleteProject(User $user, Application $application): void
    {
        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();
    }

    /**
     * @return list<Request>
     */
    private function deletes(): array
    {
        return Http::recorded()
            ->map(static fn (array $pair): Request => $pair[0])
            ->filter(static fn (Request $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/projects/site1'))
            ->values()
            ->all();
    }

    private function record(int $engineBackupId, ?int $userId = null): KeptBackup
    {
        return KeptBackup::query()->create([
            'engine_id' => 1,
            'engine_backup_id' => $engineBackupId,
            'project_username' => 'old1',
            'domain' => 'old1.example.com',
            'user_id' => $userId,
            'service_id' => VirtualService::ID,
            'project_deleted_at' => now(),
        ]);
    }

    public function test_community_keeps_no_backups_of_a_deleted_project_no_one_could_restore_them(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->keepingEngine();

        // Engine: core/app/Http/Controllers/UserController.php:1370 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1'], 'kept_backup_ids' => []])]);

        $this->deleteProject($user, $application);

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
        $this->assertSame([], $this->deletes()[0]->data(), 'no keep_backups: the Client Area does not restore them and Community has no Admin Area');
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/backups/kept'));
        $this->assertSame(0, KeptBackup::query()->count());
    }

    public function test_the_client_area_neither_lists_nor_takes_a_kept_backup(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();
        $this->keepingEngine();
        $record = $this->record(5);

        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => []])]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:197 (a new route with no legacy caller: the wizard's backup list; the closest legacy call reads a project's backups)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:197
        $this->actingAs($user)->getJson('/api/backups/restorable')->assertOk()->assertJsonPath('data', []);

        foreach ([['instance_id' => null], []] as $instance) {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:227 (a new route: the closest legacy call is the wizard's install)
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the alert shows the error message)
            $this->actingAs($user)->postJson('/api/projects/from-backup', $instance + [
                'service_id' => VirtualService::ID,
                'backup_id' => $record->id,
                'domain' => 'shop.example.org',
            ])->assertStatus(422)->assertJsonValidationErrors('instance_id');
        }

        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/backups/kept'));
        $this->assertNotNull($record->fresh(), 'the record stays for the administrator');
    }

    public function test_a_delete_keeps_the_backups_where_the_engine_can_and_records_them(): void
    {
        $this->adminPanel();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $application->forceFill(['domain' => 'site1.example.com'])->save();
        $this->keepingEngine();

        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:1370 -> UserController::destroy (`kept_backup_ids`)
            'engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1'], 'kept_backup_ids' => [5, 6]]),
            // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index
            'engine.example.com/api/backups/kept*' => Http::response(['data' => [
                $this->keptBackup(6, 'site1', ['kind' => 'scheduled', 'size_bytes' => 4096]),
                $this->keptBackup(5),
            ]]),
        ]);

        $this->deleteProject($user, $application);

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
        $deletes = $this->deletes();
        $this->assertCount(1, $deletes);
        $this->assertSame(['keep_backups' => true], $deletes[0]->data());
        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/backups/kept?project_username=site1'));

        $kept = KeptBackup::query()->orderBy('engine_backup_id')->get();
        $this->assertCount(2, $kept);
        $this->assertSame([1, 5, 'site1', 'site1.example.com', null, VirtualService::ID, 'container', 3072], [
            $kept[0]->engine_id, $kept[0]->engine_backup_id, $kept[0]->project_username, $kept[0]->domain,
            $kept[0]->user_id, $kept[0]->service_id, $kept[0]->project_kind, $kept[0]->size_bytes,
        ]);
        $this->assertSame('2026-12-30T10:00:00+00:00', $kept[0]->expires_at?->toIso8601String());
        $this->assertSame(['scheduled', 4096], [$kept[1]->kind, $kept[1]->size_bytes]);
    }

    public function test_an_engine_that_keeps_them_but_cannot_restore_them_deletes_them_with_the_project(): void
    {
        $this->adminPanel();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->engineFeatures([EngineFeatures::BACKUP_KEEP_ON_DELETE]);

        // Engine: core/app/Http/Controllers/UserController.php:1370 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1'], 'kept_backup_ids' => []])]);

        $this->deleteProject($user, $application);

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
        $deletes = $this->deletes();
        $this->assertCount(1, $deletes);
        $this->assertSame([], $deletes[0]->data());
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/backups/kept'));
        $this->assertSame(0, KeptBackup::query()->count());
    }

    public function test_without_the_engine_feature_the_backups_go_with_the_project(): void
    {
        $this->adminPanel();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // Engine: core/app/Http/Controllers/UserController.php:1370 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1']])]);

        $this->deleteProject($user, $application);

        $this->assertSame([], $this->deletes()[0]->data());
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/backups/kept'));
        $this->assertSame(0, KeptBackup::query()->count());
    }

    public function test_a_staging_copy_keeps_no_backups(): void
    {
        $this->adminPanel();
        $user = User::factory()->create();
        $live = $this->syncedApplication($user, 'live1');
        $staging = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'domain' => 'staging.live1.example.com', 'status' => 'active', 'staging_of_id' => $live->id]);
        $this->keepingEngine();

        // Engine: core/app/Http/Controllers/UserController.php:1370 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1'], 'kept_backup_ids' => []])]);

        app(\PanelAlpha\ClientArea\Projects\ProjectService::class)->delete($staging);

        $this->assertSame([], $this->deletes()[0]->data());
        $this->assertSame(0, KeptBackup::query()->count());
    }

    public function test_a_token_that_may_not_keep_them_deletes_them_with_the_project(): void
    {
        $this->adminPanel();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->keepingEngine();

        // Engine: core/app/Http/Controllers/UserController.php:1364 -> UserController::destroy (refused, then without keep_backups)
        Http::fake(['engine.example.com/api/projects/site1' => Http::sequence()
            // Engine: core/app/Auth/TokenAbilities.php:84 -> PROJECT_DELETE_OPERATOR_FIELDS (403: `keep_backups` is an operator field)
            ->push(['message' => 'This token may not send keep_backups.'], 403)
            // Engine: core/app/Http/Controllers/UserController.php:1370 -> UserController::destroy
            ->push(['data' => ['username' => 'site1'], 'kept_backup_ids' => []]),
        ]);

        $this->deleteProject($user, $application);

        $deletes = $this->deletes();
        $this->assertCount(2, $deletes);
        $this->assertSame(['keep_backups' => true], $deletes[0]->data());
        $this->assertSame([], $deletes[1]->data());
        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
        $this->assertSame(0, KeptBackup::query()->count());
    }

    public function test_the_sync_drops_the_records_the_engine_no_longer_keeps_and_none_is_restorable_before_it_restores_them(): void
    {
        $this->configureEngine();
        $this->engineFeatures([EngineFeatures::BACKUP_KEEP_ON_DELETE]);
        $this->record(5);
        $this->record(6);

        // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index (6 was deleted or expired)
        Http::fake(['engine.example.com/api/backups/kept*' => Http::response(['data' => [$this->keptBackup(5, 'old1')]])]);

        $this->assertSame([1 => false], app(KeptBackups::class)->synced());

        $kept = KeptBackup::query()->sole();
        $this->assertSame([5, 'container'], [$kept->engine_backup_id, $kept->project_kind]);
        $this->assertSame(KeptBackups::SERVER_UNSUPPORTED, KeptBackups::status($kept, false));
        $this->assertSame(KeptBackups::SERVER_UNREACHABLE, KeptBackups::status($kept, null));
    }

    public function test_the_daily_sync_follows_the_engine_and_leaves_an_unreadable_one_alone(): void
    {
        $this->configureEngine();
        $this->engineFeatures([EngineFeatures::BACKUP_KEEP_ON_DELETE]);
        $this->record(5);

        // Engine: core/app/Http/Controllers/KeptBackupController.php:38 -> 403 for a project-scoped token
        Http::fake(['engine.example.com/api/backups/kept*' => Http::sequence()
            ->push(['message' => 'Forbidden'], 403)
            // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index
            ->push(['data' => []]),
        ]);

        app(KeptBackups::class)->syncAll();
        $this->assertSame(1, KeptBackup::query()->count());

        app(KeptBackups::class)->syncAll();
        $this->assertSame(0, KeptBackup::query()->count());
    }

    public function test_the_status_names_why_a_kept_backup_cannot_be_restored_now(): void
    {
        $record = $this->record(5);
        $with = static function (KeptBackup $kept, array $data): KeptBackup {
            $kept->engine_data = $data;

            return $kept;
        };

        $this->assertNull(KeptBackups::status($with($record, $this->keptBackup(5)), true));
        $this->assertSame(KeptBackups::DELETING, KeptBackups::status($with($record, $this->keptBackup(5, 'old1', ['async_status' => ['backup' => 'completed', 'delete' => 'pending']])), null));
        $this->assertNull(KeptBackups::status($with($record, $this->keptBackup(5, 'old1', ['async_status' => ['backup' => 'completed', 'delete' => 'failed']])), true), 'a delete the store refused leaves the backup restorable');
        $this->assertSame(KeptBackups::INCOMPLETE, KeptBackups::status($with($record, $this->keptBackup(5, 'old1', ['contents' => ['files' => true, 'databases' => false]])), true));
        // Engine: core/app/Lib/Backup/ManifestKey/RecordedEncryption.php:40-44 -> sealed with a key this Engine does not hold
        $this->assertSame(KeptBackups::KEY_MISMATCH, KeptBackups::status($with($record, $this->keptBackup(5, 'old1', ['encryption' => ['cipher' => 'xchacha20poly1305', 'key_fingerprint' => 'ab12', 'readable' => false]])), true));
        $this->assertNull(KeptBackups::status($with($record, $this->keptBackup(5, 'old1', ['encryption' => ['cipher' => 'xchacha20poly1305', 'key_fingerprint' => 'ab12', 'readable' => true]])), true));
        // Engine: core/app/Lib/Backup/ManifestKey/RecordedEncryption.php:14 -> NOT_RECORDED: unknown, not a mismatch
        $this->assertNull(KeptBackups::status($with($record, $this->keptBackup(5, 'old1', ['encryption' => ['recorded' => false]])), true));

        $record->restore_refused_code = 'backup_project_record_unreadable';
        $this->assertSame('backup_project_record_unreadable', KeptBackups::status($with($record, $this->keptBackup(5)), true));
        $this->assertSame(__('client-area::general.kept_backup.backup_project_record_unreadable'), KeptBackups::refusalMessage('backup_project_record_unreadable'));
        $this->assertSame(__('client-area::general.kept_backup.unrestorable'), KeptBackups::refusalMessage('something_new'));
    }

    public function test_the_administrators_restore_makes_the_project_from_a_kept_backup(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $this->configureEngine();
        $this->engineFeatures([EngineFeatures::BACKUP_KEEP_ON_DELETE, EngineFeatures::KEPT_BACKUP_RESTORE_INTO]);
        $record = $this->record(5);

        Http::fake([
            // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index
            'engine.example.com/api/backups/kept' => Http::response(['data' => [$this->keptBackup(5, 'old1')]]),
            // Engine: core/app/Http/Controllers/KeptBackupController.php:187-190 -> KeptBackupController::restoreInto (202, UserResource + task_id)
            'engine.example.com/api/backups/kept/5/restore-into' => Http::response([
                'data' => $this->engineProject(12, 'shop', ['domain' => 'shop.example.org', 'status' => 'pending']),
                'task_id' => 79,
            ], 202),
        ]);

        $result = app(ProjectFromBackupService::class)->restoreKept($user, VirtualService::ID, $record, 'shop.example.org', null);

        $created = Application::query()->where('engine_username', 'shop')->firstOrFail();
        $this->assertTrue($result->application->is($created));
        $this->assertSame('pending', $created->status);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/backups/kept/5/restore-into')
            && $request->data() === ['new_username' => 'shop', 'domain' => 'shop.example.org']);
        Queue::assertPushed(WatchRestoreIntoJob::class, static fn (WatchRestoreIntoJob $job): bool => $job->applicationId === $created->id);
        $this->assertNotNull($record->fresh(), 'the kept backup stays');
    }

    public function test_a_kept_backup_is_refused_where_the_engine_does_not_restore_it(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();
        $this->engineFeatures([EngineFeatures::BACKUP_KEEP_ON_DELETE]);
        $record = $this->record(5);

        // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index
        Http::fake(['engine.example.com/api/backups/kept' => Http::response(['data' => [$this->keptBackup(5, 'old1')]])]);

        $this->assertSame([__('client-area::general.kept_backup.server_unsupported')], $this->refusal($user, $record));
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/restore-into'));
    }

    /**
     * The Engine's 409 for a kept backup whose record of the deleted project it
     * cannot read, before it creates anything.
     *
     * @return array<string, mixed>
     */
    private static function unreadable(string $code): array
    {
        return [
            'message' => 'The MySQL password hashes kept with this backup cannot be decrypted: the engine\'s APP_KEY changed since the project was deleted.',
            'errors' => ['backup' => ['The MySQL password hashes kept with this backup cannot be decrypted.']],
            'problems' => [['field' => 'backup', 'code' => $code, 'message' => 'The MySQL password hashes kept with this backup cannot be decrypted.']],
        ];
    }

    /**
     * The administrator's restore of the record into the Community service,
     * which must be refused: the `backup_id` messages.
     *
     * @return list<string>
     */
    private function refusal(User $user, KeptBackup $record): array
    {
        try {
            app(ProjectFromBackupService::class)->restoreKept($user, VirtualService::ID, $record, 'shop.example.org', null);
        } catch (ValidationException $e) {
            return array_values($e->errors()['backup_id'] ?? []);
        }
        $this->fail('The restore was not refused.');
    }

    private function restoreIntoCalls(): int
    {
        return Http::recorded()->filter(static fn (array $pair): bool => str_ends_with($pair[0]->url(), '/backups/kept/5/restore-into'))->count();
    }

    public function test_a_kept_backup_the_engine_can_no_longer_read_is_refused_marked_and_no_longer_restorable(): void
    {
        Log::spy();
        $user = User::factory()->create();
        $this->configureEngine();
        $this->keepingEngine();
        $record = $this->record(5);

        Http::fake([
            // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index (the Engine still keeps it)
            'engine.example.com/api/backups/kept' => Http::response(['data' => [$this->keptBackup(5, 'old1')]]),
            // Engine: core/app/Lib/Project/Restore/KeptBackupSource.php:119-124 -> 409 `backup_project_record_unreadable` from KeptBackupController.php:183-185, before the project is created
            'engine.example.com/api/backups/kept/5/restore-into' => Http::response(self::unreadable('backup_project_record_unreadable'), 409),
        ]);

        $this->assertSame([__('client-area::general.kept_backup.backup_project_record_unreadable')], $this->refusal($user, $record));

        $this->assertSame(0, Application::query()->where('engine_username', 'shop')->count(), 'nothing was created');
        $record->refresh();
        $this->assertSame(['backup_project_record_unreadable', '2.5.0'], [$record->restore_refused_code, $record->restore_refused_engine_version]);
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'can no longer restore a kept backup')
            && ($context['code'] ?? null) === 'backup_project_record_unreadable'
            && str_contains((string) ($context['reason'] ?? ''), 'APP_KEY'))->once();

        $this->assertSame('backup_project_record_unreadable', KeptBackups::status($record, app(KeptBackups::class)->synced()[1] ?? null));
        $this->assertSame([__('client-area::general.kept_backup.backup_project_record_unreadable')], $this->refusal($user, $record));
        $this->assertSame(1, $this->restoreIntoCalls(), 'a marked backup is refused without asking the Engine again');
        $this->assertSame(1, KeptBackup::query()->count(), 'the record stays, so its owner is still known');
    }

    public function test_a_kept_backup_that_records_no_project_is_refused_the_same_way(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();
        $this->keepingEngine();
        $record = $this->record(5);

        Http::fake([
            // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index
            'engine.example.com/api/backups/kept' => Http::response(['data' => [$this->keptBackup(5, 'old1')]]),
            // Engine: core/app/Lib/Backup/DeletedProject.php:32-36 -> 409 `backup_without_project_record` (none, or a later format)
            'engine.example.com/api/backups/kept/5/restore-into' => Http::response(self::unreadable('backup_without_project_record'), 409),
        ]);

        $this->assertSame([__('client-area::general.kept_backup.backup_without_project_record')], $this->refusal($user, $record));
        $this->assertSame('backup_without_project_record', $record->fresh()?->restore_refused_code);
    }

    public function test_another_engine_version_makes_restorable_again_a_backup_with_no_readable_record_but_not_one_sealed_with_an_old_app_key(): void
    {
        $this->configureEngine();
        $this->engineFeatures([EngineFeatures::BACKUP_KEEP_ON_DELETE, EngineFeatures::KEPT_BACKUP_RESTORE_INTO], '2.5.1');
        $noRecord = $this->refused(5, 'backup_without_project_record', '2.5.0');
        $sameVersion = $this->refused(6, 'backup_without_project_record', '2.5.1');
        $oldAppKey = $this->refused(7, 'backup_project_record_unreadable', '2.5.0');

        // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index
        Http::fake(['engine.example.com/api/backups/kept' => Http::response(['data' => [$this->keptBackup(5, 'old1'), $this->keptBackup(6, 'old1'), $this->keptBackup(7, 'old1')]])]);

        $restores = app(KeptBackups::class)->synced()[1] ?? null;
        $this->assertTrue($restores);

        $this->assertNull(KeptBackups::status($noRecord->refresh(), $restores), 'another Engine version may read a record this one did not');
        $this->assertSame(['backup_without_project_record', '2.5.1'], [$sameVersion->fresh()?->restore_refused_code, $sameVersion->fresh()?->restore_refused_engine_version]);
        $this->assertSame(['backup_project_record_unreadable', '2.5.0'], [$oldAppKey->fresh()?->restore_refused_code, $oldAppKey->fresh()?->restore_refused_engine_version], 'no Engine version decrypts what an APP_KEY changed since sealed');

        app(KeptBackups::class)->syncAll();
        $this->assertSame('backup_project_record_unreadable', $oldAppKey->fresh()?->restore_refused_code, 'the daily sync keeps it marked too');
        $this->assertSame(3, KeptBackup::query()->count(), 'every record stays while the Engine keeps its backup');
    }

    public function test_a_container_backup_without_the_account_configuration_is_refused_and_marked_for_good(): void
    {
        Log::spy();
        $user = User::factory()->create();
        $this->configureEngine();
        $this->keepingEngine();
        $record = $this->record(5);
        $reason = 'This backup was taken before backups held a container project\'s ~/.panelalpha, where an application keeps the settings it starts with. The project is deleted, so nothing holds them any more, and the backup cannot be restored into a new project.';

        Http::fake([
            // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index (the Engine still keeps it)
            'engine.example.com/api/backups/kept' => Http::response(['data' => [$this->keptBackup(5, 'old1')]]),
            // Engine: core/app/Lib/Project/Restore/KeptBackupSource.php:133-139 -> 409 `backup_without_account_config` from KeptBackupController.php:187-189, before the project is created
            'engine.example.com/api/backups/kept/5/restore-into' => Http::response(['message' => $reason, 'errors' => ['backup' => [$reason]], 'problems' => [['field' => 'backup', 'code' => 'backup_without_account_config', 'message' => $reason]]], 409),
        ]);

        $this->assertSame(['This backup was taken before the server could restore deleted sites of this kind, so it can no longer be restored.'], $this->refusal($user, $record));

        $this->assertSame(0, Application::query()->where('engine_username', 'shop')->count(), 'nothing was created');
        $record->refresh();
        $this->assertSame(['backup_without_account_config', '2.5.0'], [$record->restore_refused_code, $record->restore_refused_engine_version]);
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'can no longer restore a kept backup')
            && ($context['code'] ?? null) === 'backup_without_account_config'
            && str_contains((string) ($context['reason'] ?? ''), '~/.panelalpha'))->once();

        // Another Engine version does not find what the backup never held: the mark stays.
        $this->engineFeatures([EngineFeatures::BACKUP_KEEP_ON_DELETE, EngineFeatures::KEPT_BACKUP_RESTORE_INTO], '2.5.1');
        app(KeptBackups::class)->syncAll();
        $this->assertSame(['backup_without_account_config', '2.5.0'], [$record->fresh()?->restore_refused_code, $record->fresh()?->restore_refused_engine_version]);

        $this->assertSame([__('client-area::general.kept_backup.backup_without_account_config')], $this->refusal($user, $record));
        $this->assertSame(1, $this->restoreIntoCalls(), 'a marked backup is refused without asking the Engine again');
        $this->assertSame(1, KeptBackup::query()->count(), 'the record stays, so its owner is still known');
    }

    private function refused(int $backupId, string $code, string $version): KeptBackup
    {
        $record = $this->record($backupId);
        $record->forceFill(['restore_refused_code' => $code, 'restore_refused_engine_version' => $version])->save();

        return $record;
    }

    public function test_a_kept_backup_the_engine_no_longer_keeps_is_an_unknown_backup_not_an_old_engine(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();
        $this->keepingEngine();
        $record = $this->record(5);

        Http::fake([
            // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index (listed a moment ago)
            'engine.example.com/api/backups/kept' => Http::response(['data' => [$this->keptBackup(5, 'old1')]]),
            // Engine: core/app/Http/Controllers/KeptBackupController.php:197 -> keptOr404 (deleted or expired since)
            'engine.example.com/api/backups/kept/5/restore-into' => Http::response(['message' => 'Kept backup not found'], 404),
        ]);

        $this->assertSame([ProjectFromBackupService::INVALID_BACKUP], $this->refusal($user, $record));
        $this->assertNull($record->fresh()?->restore_refused_code);
    }

    public function test_the_delete_asks_the_engine_and_a_backup_it_no_longer_keeps_drops_its_record(): void
    {
        $this->configureEngine();
        $this->keepingEngine();
        $record = $this->record(5);
        $gone = $this->record(6);
        $readOnly = $this->record(7);

        Http::fake([
            // Engine: core/app/Http/Controllers/KeptBackupController.php:109-117 -> KeptBackupController::destroy (202, the backup + task_id)
            'engine.example.com/api/backups/kept/5' => Http::response(['data' => $this->keptBackup(5, 'old1', ['async_status' => ['backup' => 'completed', 'delete' => 'pending']]), 'task_id' => 81], 202),
            // Engine: core/app/Http/Controllers/KeptBackupController.php:202 -> keptOr404
            'engine.example.com/api/backups/kept/6' => Http::response(['message' => 'Kept backup not found'], 404),
            // Engine: core/app/Http/Controllers/KeptBackupController.php:106 -> 409 `backup_container_read_only` (core/app/Lib/Backup/KeptBackupDeletion.php:21)
            'engine.example.com/api/backups/kept/7' => Http::response(['message' => "Backup container 'old-nas' is read-only: backup 7 was not deleted.", 'code' => 'backup_container_read_only', 'container' => 'old-nas'], 409),
        ]);

        app(KeptBackups::class)->delete($record);
        app(KeptBackups::class)->delete($gone);
        try {
            app(KeptBackups::class)->delete($readOnly);
            $this->fail('A backup in a read-only store was deleted.');
        } catch (\PanelAlpha\EngineClient\Exceptions\EngineRequestException $e) {
            $this->assertTrue(\PanelAlpha\EngineClient\Api\ProjectsApi::refusedByReadOnlyStore($e));
        }
        $this->assertNotNull($readOnly->fresh(), 'the store refused: the record stays');

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/backups/kept/5'));
        $this->assertSame(KeptBackups::DELETING, KeptBackups::status($record->refresh(), true), 'the record goes once the kept list drops it');
        $this->assertNull($gone->fresh());
    }

    public function test_a_failed_restore_of_a_kept_backup_shows_the_engines_reason_and_the_project_can_be_deleted(): void
    {
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $this->configureEngine();
        $this->keepingEngine();
        $record = $this->record(5);
        $created = Application::query()->create(['engine_id' => 1, 'engine_username' => 'shop', 'domain' => 'shop.example.org', 'status' => 'pending']);

        Http::fake([
            // Engine: core/app/Lib/Project/ProjectRestore.php:258-265 -> markFailed (the project stays, active, with the reason; a container WordPress deployed from git fails here today)
            'engine.example.com/api/projects/shop' => Http::sequence()
                ->push(['data' => $this->engineProject(12, 'shop', [
                    'domain' => 'shop.example.org',
                    'details' => ['template' => 'dind', 'deployment_status' => 'failed', 'async_status' => ['restore' => 'failed'], 'error' => 'env file /home/shop/.panelalpha/wordpress/wordpress.env not found'],
                ])])
                // Engine: core/app/Http/Controllers/UserController.php:1370 -> UserController::destroy (`kept_backup_ids`: the failed project has none)
                ->push(['data' => ['username' => 'shop'], 'kept_backup_ids' => []]),
        ]);

        (new WatchRestoreIntoJob($created->id, now()->getTimestamp()))->handle(app(ApplicationSynchronizer::class));

        Event::assertDispatched(ClientAreaNotificationRequested::class, static fn (ClientAreaNotificationRequested $event): bool => $event->type === WatchRestoreIntoJob::FAILED_TYPE
            && $event->isError
            && $event->message === 'env file [path] not found');
        $this->assertNotNull($created->fresh(), 'the failed project stays, to inspect or delete');

        $this->deleteProject($user, $created);

        $this->assertDatabaseMissing('applications', ['id' => $created->id]);
        $this->assertNotNull($record->fresh(), 'the kept backup it came from stays');
    }
}
