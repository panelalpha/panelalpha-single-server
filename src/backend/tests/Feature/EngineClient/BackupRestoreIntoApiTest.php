<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Engine-client's restore-into, kept backups and the project delete that keeps
 * them, on an Engine that lists the 2.4.1 backup features and on one that
 * does not.
 *
 * Engine (develop-2-4-1): `POST /projects/{u}/backups/{id}/restore-into` takes
 * `limits` and `settings` where `backup_restore_into` is listed
 * (core/app/Lib/Host/ApiFeatures.php:30, core/app/Http/Requests/BackupRestoreIntoRequest.php:51);
 * `DELETE /projects/{u}` takes `keep_backups` and `GET /backups/kept` lists them
 * where `backup_keep_on_delete` is listed (core/app/Lib/Host/ApiFeatures.php:42).
 * The panel sends `keep_backups` only where the Engine also lists
 * `backup_kept_restore_into` (2.5.0), which restores a kept backup:
 * `POST /backups/kept/{id}/restore-into` takes the body of the project's
 * restore-into and answers the same way, and refuses with 409 a backup whose
 * record of the deleted project it cannot read
 * (core/app/Http/Controllers/KeptBackupController.php:179-191).
 */
final class BackupRestoreIntoApiTest extends TestCase
{
    use EngineFixtures;

    private function client(): EngineClient
    {
        return new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token'));
    }

    /**
     * @param  list<string>  $features
     */
    private function engine(array $features): EngineClient
    {
        EngineFeatures::remember($this->client(), ['features' => $features, 'version' => '2.4.1']);

        return $this->client();
    }

    /**
     * @return list<Request>
     */
    private function sent(string $method, string $suffix): array
    {
        return Http::recorded()
            ->map(static fn (array $pair): Request => $pair[0])
            ->filter(static fn (Request $r): bool => $r->method() === $method && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), $suffix))
            ->values()
            ->all();
    }

    private function fakeRestoreInto(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:291 -> BackupController::restoreInto (202, UserResource + task_id)
            'engine.example.com/api/projects/site1/backups/5/restore-into' => Http::response(['data' => ['id' => 12, 'username' => 'shop', 'domain' => 'shop.example.org'], 'task_id' => 77], 202),
        ]);
    }

    public function test_an_engine_that_takes_limits_gets_them_as_the_limits_and_settings_groups(): void
    {
        $this->fakeRestoreInto();

        $answer = (new BackupsApi($this->engine([EngineFeatures::BACKUP_RESTORE_INTO])))->restoreInto(
            new EngineProject(1, 'site1'),
            5,
            ['new_username' => 'shop', 'domain' => 'shop.example.org'],
            ['disk_space_limit' => 2048, 'memory_limit' => 1024, 'php_fpm_pool_settings' => 'pm.max_children=5'],
        );

        $this->assertSame(['username' => 'shop', 'task_id' => 77, 'limits_applied' => true], [
            'username' => $answer['project']['username'] ?? null,
            'task_id' => $answer['task_id'],
            'limits_applied' => $answer['limits_applied'],
        ]);
        $requests = $this->sent('POST', '/restore-into');
        $this->assertCount(1, $requests);
        $this->assertSame([
            'new_username' => 'shop',
            'domain' => 'shop.example.org',
            'limits' => ['disk' => 2048, 'memory' => 1024],
            'settings' => ['php_fpm_pool_settings' => 'pm.max_children=5'],
        ], $requests[0]->data());
    }

    public function test_an_older_engine_gets_no_limits_and_the_caller_is_told(): void
    {
        $this->fakeRestoreInto();

        $answer = (new BackupsApi($this->engine([])))->restoreInto(
            new EngineProject(1, 'site1'),
            5,
            ['new_username' => 'shop'],
            ['memory_limit' => 1024],
        );

        $this->assertFalse($answer['limits_applied']);
        $this->assertSame(['new_username' => 'shop'], $this->sent('POST', '/restore-into')[0]->data());
    }

    public function test_a_refused_limit_is_named_by_its_flat_field(): void
    {
        Http::fake([
            // Engine: core/app/Http/Requests/BackupRestoreIntoRequest.php:117 -> limitField (a typed refusal names `limits.memory`)
            'engine.example.com/api/projects/site1/backups/5/restore-into' => Http::response([
                'message' => 'The memory limit is too low.',
                'errors' => ['limits.memory' => ['The memory limit is too low.']],
                'problems' => [['field' => 'limits.memory', 'code' => 'below_minimum', 'message' => 'The memory limit is too low.']],
            ], 422),
        ]);

        try {
            (new BackupsApi($this->engine([EngineFeatures::BACKUP_RESTORE_INTO])))->restoreInto(new EngineProject(1, 'site1'), 5, ['new_username' => 'shop'], ['memory_limit' => 64]);
            $this->fail('The refusal was not thrown.');
        } catch (EngineValidationException $e) {
            $this->assertArrayHasKey('memory_limit', $e->errors);
            $this->assertArrayNotHasKey('limits.memory', $e->errors);
        }
    }

    public function test_the_delete_sends_keep_backups_only_when_asked(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:1370 -> UserController::destroy (`kept_backup_ids`)
            'engine.example.com/api/projects/site1' => Http::response(['data' => ['username' => 'site1'], 'kept_backup_ids' => [5, 6]]),
        ]);
        $projects = new ProjectsApi($this->engine([EngineFeatures::BACKUP_KEEP_ON_DELETE, EngineFeatures::KEPT_BACKUP_RESTORE_INTO]));

        $this->assertTrue($projects->keepsBackupsOnDelete());
        $this->assertSame([5, 6], $projects->delete(new EngineProject(1, 'site1'), true)->json('kept_backup_ids'));
        $projects->delete(new EngineProject(1, 'site1'));

        $deletes = $this->sent('DELETE', '/projects/site1');
        $this->assertCount(2, $deletes);
        $this->assertSame(['keep_backups' => true], $deletes[0]->data());
        $this->assertSame([], $deletes[1]->data());
        $this->assertFalse((new ProjectsApi($this->engine([])))->keepsBackupsOnDelete());
    }

    public function test_an_engine_that_keeps_backups_but_cannot_restore_them_is_not_asked_to_keep_them(): void
    {
        $engine = $this->engine([EngineFeatures::BACKUP_KEEP_ON_DELETE]);

        $this->assertFalse((new ProjectsApi($engine))->keepsBackupsOnDelete());
        // The backups it already kept are still listed.
        $this->assertTrue((new BackupsApi($engine))->keepsBackupsOnDelete());
        $this->assertFalse((new BackupsApi($engine))->restoresKept());
        $this->assertFalse((new ProjectsApi($this->engine([EngineFeatures::KEPT_BACKUP_RESTORE_INTO])))->keepsBackupsOnDelete());
    }

    public function test_the_kept_list_is_read_by_project_name(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/KeptBackupController.php:56 -> KeptBackupController::index (KeptBackupResource rows)
            'engine.example.com/api/backups/kept*' => Http::response(['data' => [
                ['id' => 5, 'username' => 'site1', 'project_username' => 'site1', 'project_kind' => 'container', 'project_deleted_at' => '2026-11-30T10:00:00+00:00', 'expires_at' => '2026-12-30T10:00:00+00:00'],
            ]]),
        ]);
        $backups = new BackupsApi($this->engine([EngineFeatures::BACKUP_KEEP_ON_DELETE, EngineFeatures::BACKUP_RESTORE_INTO_CLASSIC]));

        $this->assertSame(5, $backups->kept('site1')[0]['id'] ?? null);
        $this->assertTrue($backups->keepsBackupsOnDelete());
        $this->assertTrue($backups->restoresClassic());
        $this->assertFalse($backups->restoresKept());
        $this->assertFalse($backups->takesRestoreLimits());
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
            && str_contains($request->url(), '/backups/kept?project_username=site1'));
    }

    public function test_a_kept_backup_restores_into_a_new_project_with_the_body_and_answer_of_the_project_restore_into(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/KeptBackupController.php:187-190 -> KeptBackupController::restoreInto (202, UserResource + task_id)
            'engine.example.com/api/backups/kept/5/restore-into' => Http::response(['data' => ['id' => 12, 'username' => 'shop', 'domain' => 'shop.example.org', 'status' => 'pending'], 'task_id' => 79], 202),
        ]);
        $backups = new BackupsApi($this->engine([EngineFeatures::BACKUP_RESTORE_INTO, EngineFeatures::BACKUP_KEEP_ON_DELETE, EngineFeatures::KEPT_BACKUP_RESTORE_INTO]));

        $this->assertTrue($backups->restoresKept());
        $answer = $backups->restoreKeptInto(5, ['new_username' => 'shop', 'domain' => 'shop.example.org'], ['disk_space_limit' => 2048, 'memory_limit' => 1024]);

        $this->assertSame(['shop', 79, true], [$answer['project']['username'] ?? null, $answer['task_id'], $answer['limits_applied']]);
        $requests = $this->sent('POST', '/backups/kept/5/restore-into');
        $this->assertCount(1, $requests);
        // Engine: core/app/Http/Requests/KeptBackupRestoreIntoRequest.php:9 -> the body of BackupRestoreIntoRequest
        $this->assertSame([
            'new_username' => 'shop',
            'domain' => 'shop.example.org',
            'limits' => ['disk' => 2048, 'memory' => 1024],
        ], $requests[0]->data());
    }

    public function test_a_kept_backup_the_engine_cannot_read_is_a_409_naming_why(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/KeptBackupController.php:183-185 -> KeptBackupController::restoreInto reads the kept record before it creates the project
            'engine.example.com/api/backups/kept/5/restore-into' => Http::sequence()
                // Engine: core/app/Lib/Project/Restore/KeptBackupSource.php:119-124 -> 409 `backup_project_record_unreadable` (a changed APP_KEY), rendered by core/app/Exceptions/Handler.php:200-209
                ->push(['message' => 'The MySQL password hashes kept with this backup cannot be decrypted.', 'errors' => ['backup' => ['The MySQL password hashes kept with this backup cannot be decrypted.']], 'problems' => [['field' => 'backup', 'code' => 'backup_project_record_unreadable', 'message' => 'The MySQL password hashes kept with this backup cannot be decrypted.']]], 409)
                // Engine: core/app/Lib/Backup/DeletedProject.php:32-36 -> 409 `backup_without_project_record` (none, or a later format)
                ->push(['message' => 'This backup does not record the project.', 'errors' => ['backup' => ['This backup does not record the project.']], 'problems' => [['field' => 'backup', 'code' => 'backup_without_project_record', 'message' => 'This backup does not record the project.']]], 409)
                // Engine: core/app/Lib/Project/Restore/KeptBackupSource.php:133-139 -> 409 `backup_without_account_config` (a container project's backup taken before backups held its ~/.panelalpha)
                ->push(['message' => 'This backup was taken before backups held a container project\'s ~/.panelalpha, where an application keeps the settings it starts with. The project is deleted, so nothing holds them any more, and the backup cannot be restored into a new project.', 'errors' => ['backup' => ['This backup was taken before backups held a container project\'s ~/.panelalpha, where an application keeps the settings it starts with. The project is deleted, so nothing holds them any more, and the backup cannot be restored into a new project.']], 'problems' => [['field' => 'backup', 'code' => 'backup_without_account_config', 'message' => 'This backup was taken before backups held a container project\'s ~/.panelalpha, where an application keeps the settings it starts with. The project is deleted, so nothing holds them any more, and the backup cannot be restored into a new project.']]], 409),
        ]);
        $backups = new BackupsApi($this->engine([EngineFeatures::BACKUP_RESTORE_INTO, EngineFeatures::KEPT_BACKUP_RESTORE_INTO]));

        foreach (['backup_project_record_unreadable', 'backup_without_project_record', 'backup_without_account_config'] as $expected) {
            try {
                $backups->restoreKeptInto(5, ['new_username' => 'shop']);
                $this->fail('The refusal was not thrown.');
            } catch (EngineRequestException $e) {
                $this->assertSame(409, $e->engineStatus);
                $this->assertSame($expected, $e->problems[0]['code'] ?? null);
            }
        }
    }
}
