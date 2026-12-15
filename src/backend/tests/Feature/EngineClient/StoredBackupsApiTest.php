<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Projects\StoredBackupFailure;
use PanelAlpha\ClientArea\Projects\TemplateInstallFailure;
use PanelAlpha\ClientArea\Provisioning\CrossServerRefusal;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Api\StoredBackupsApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\StoredBackup;
use PanelAlpha\EngineClient\Support\StoredBackupRefusal;
use PanelAlpha\EngineClient\Support\TaskOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Engine-client's calls for a backup another Engine wrote to a store (Engine
 * 2.5.0, `backup_source_stored`): the list and the inspect of
 * `/backup-containers/{container}/stored-backups`, the `backup` source of a
 * new project and of a fill, the read-only container fields, every refusal
 * code with the words the panel gives it, and a failed task's
 * `details.error_code`.
 *
 * Engine (develop-2-5-0): core/app/Http/Controllers/StoredBackupController.php:53, :98;
 * core/app/Lib/Backup/Stored/ProjectBackupRestore.php:32-55;
 * core/app/Lib/Host/ApiFeatures.php:59.
 */
final class StoredBackupsApiTest extends TestCase
{
    use EngineFixtures;

    /**
     * @param  list<string>  $features
     */
    private function engine(array $features): EngineClient
    {
        $client = new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token'));
        EngineFeatures::remember($client, ['features' => $features, 'version' => '2.5.0']);

        return $client;
    }

    /**
     * The inspect answer of a whole backup of a PHP hosting WordPress site.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function inspected(array $overrides = []): array
    {
        return array_replace([
            'project' => 'shop',
            'backup' => 12,
            'container_id' => 30,
            'size_bytes' => 4096,
            'created_at' => '2026-12-01T08:00:00Z',
            'kind' => 'manual',
            'contents' => ['files' => true, 'databases' => true],
            'runtime' => 'php_hosting',
            'items_present' => ['files.tar.gz', 'shop_wp.sql.gz'],
            'missing' => [],
            'restorable' => true,
            'refusal' => null,
            'encryption' => null,
            'manifest' => [
                'schema_version' => 1,
                'engine' => ['version' => '2.5.0'],
                'backup' => ['id' => 12, 'kind' => 'manual', 'note' => null, 'contents' => ['files' => true, 'databases' => true], 'created_at' => '2026-12-01T08:00:00Z'],
                'project' => ['username' => 'shop', 'runtime' => 'php_hosting'],
                'domains' => [
                    // The Engine shows no secret value: `{"hidden": true}` stands for each (a plain manifest).
                    ['domain' => 'shop.example.org', 'type' => 'main', 'details' => ['php_version' => '8.3'], 'certificate' => ['kind' => 'issued', 'files' => ['cert' => ['hidden' => true]]]],
                    ['domain' => 'blog.example.org', 'type' => 'addon', 'details' => ['php_version' => '8.2', 'aliases' => ['www.blog.example.org']], 'certificate' => ['kind' => 'self_signed']],
                    ['domain' => 'm.shop.example.org', 'type' => 'sub', 'details' => ['parent_domain' => 'shop.example.org'], 'certificate' => ['kind' => 'self_signed']],
                    ['domain' => 'shop.server.example.net', 'type' => 'addon', 'details' => ['is_example_domain' => true], 'certificate' => ['kind' => 'self_signed']],
                ],
                'php' => ['account_directives' => [], 'fpm_pool' => [], 'lsphp' => []],
                'cron_jobs' => [['command' => 'php /home/shop/public_html/wp-cron.php', 'service' => null, 'minute' => '*/5', 'hour' => '*', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*']],
                'ftp_accounts' => [['user' => 'shop_ftp', 'directory' => '/', 'details' => [], 'password_hash' => ['hidden' => true]]],
                'sftp_accounts' => [],
                'access' => ['site_password' => ['enabled' => true, 'hash' => ['hidden' => true], 'version' => 2], 'overlay' => null, 'overlay_show_global' => null, 'public_routing' => null, 'proxy_rules' => [], 'backup_schedule' => null, 'settings' => []],
                'wordpress' => ['home' => 'https://shop.example.org', 'version' => '6.8'],
                'items' => [],
                'incomplete' => [],
            ],
        ], $overrides);
    }

    public function test_the_feature_decides_the_calls(): void
    {
        $this->assertFalse((new StoredBackupsApi($this->engine([])))->available());
        $this->assertFalse((new ProjectsApi($this->engine([])))->restoresStoredBackups());
        $this->assertTrue((new StoredBackupsApi($this->engine([EngineFeatures::BACKUP_SOURCE_STORED])))->available());
        $this->assertTrue((new ProjectsApi($this->engine([EngineFeatures::BACKUP_SOURCE_STORED])))->restoresStoredBackups());

        // The read-only container field is sent only to an Engine that lists it.
        $this->assertSame([], (new BackupsApi($this->engine([EngineFeatures::BACKUP_SOURCE_STORED])))->readOnlyFields());
        $this->assertSame(['read_only' => true], (new BackupsApi($this->engine([EngineFeatures::BACKUP_CONTAINER_READ_ONLY])))->readOnlyFields());
        $this->assertTrue(BackupsApi::isReadOnly(['id' => 1, 'read_only' => true]));
        $this->assertFalse(BackupsApi::isReadOnly(['id' => 1]));
    }

    public function test_the_list_and_the_inspect_read_the_store(): void
    {
        Http::fake([
            // Engine: core/app/Lib/Backup/Stored/StoredBackup.php:108-119 (summary)
            'engine.example.com/api/backup-containers/30/stored-backups?project=shop' => Http::response(['data' => [
                ['project' => 'shop', 'backup' => 12, 'created_at' => '2026-12-01T08:00:00Z', 'kind' => 'manual', 'contents' => ['files' => true, 'databases' => true], 'size_bytes' => 4096, 'runtime' => 'php_hosting', 'encryption' => null],
                ['project' => 'shop', 'backup' => 13, 'created_at' => null, 'kind' => null, 'contents' => null, 'size_bytes' => 10, 'runtime' => null, 'encryption' => null, 'error' => 'manifest_schema_unsupported'],
            ]]),
            // Engine: core/app/Http/Controllers/StoredBackupController.php:102-107 (show)
            'engine.example.com/api/backup-containers/30/stored-backups/shop/12' => Http::response(['data' => self::inspected()]),
        ]);
        $api = new StoredBackupsApi($this->engine([EngineFeatures::BACKUP_SOURCE_STORED]));

        $listed = $api->list(30, 'shop');
        $this->assertSame([12, 13], array_column($listed, 'backup'));
        $this->assertSame('manifest_schema_unsupported', $listed[1]['error']);

        $backup = $api->inspect(30, 'shop', 12);
        $this->assertTrue($backup->restorable);
        $this->assertNull($backup->refusalCode);
        $this->assertSame(['shop', 12, 'php_hosting', 4096], [$backup->project, $backup->backup, $backup->runtime, $backup->sizeBytes]);
        $this->assertTrue($backup->isWordPress());
        $this->assertFalse($backup->isContainer());
        $this->assertSame('shop.example.org', $backup->mainDomain());
        $this->assertSame('8.3', $backup->mainPhpVersion());
        // The Engine's own example domain is not an additional domain; addon domains come before subdomains.
        $this->assertSame(['blog.example.org', 'm.shop.example.org'], array_column($backup->extraDomains(), 'domain'));
        $this->assertSame('8.2', $backup->extraDomains()[0]['php_version']);
        $this->assertSame('shop.example.org', $backup->extraDomains()[1]['parent_domain']);
        $this->assertSame('*/5', $backup->cronJobs()[0]['minute']);
        // Only what this project had: no access rules here.
        $this->assertSame(['extra_domains', 'certificates', 'cron_jobs', 'ftp_logins', 'php', 'site_password'], $backup->notRestored());
        $this->assertSame(['type' => 'backup', 'container' => 30, 'project' => 'shop', 'backup' => 12], StoredBackupsApi::source(30, 'shop', 12));
    }

    public function test_a_backup_that_cannot_be_restored_says_why(): void
    {
        $backup = StoredBackup::fromEngine(self::inspected([
            'missing' => ['files.tar.gz'],
            'restorable' => false,
            'refusal' => ['code' => 'backup_items_missing', 'message' => "Backup 12 of 'shop' lacks items its manifest lists."],
        ]));

        $this->assertFalse($backup->restorable);
        $this->assertSame(StoredBackupRefusal::BACKUP_ITEMS_MISSING, $backup->refusalCode);
        $this->assertSame(['files.tar.gz'], $backup->missing);

        // An answer that does not say `restorable` is never restored from.
        $this->assertFalse(StoredBackup::fromEngine(['project' => 'shop', 'backup' => 12])->restorable);
        // A container project has no PHP version of its own.
        $container = StoredBackup::fromEngine(self::inspected(['runtime' => 'container']));
        $this->assertNull($container->mainPhpVersion());
        $this->assertNotContains('php', $container->notRestored());
    }

    public function test_a_new_project_and_a_fill_take_the_backup_source(): void
    {
        Http::fake([
            // Engine: core/app/Lib/Backup/Template/TemplateRestore.php:222-234 (the task a create answers)
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 77, 'username' => 'shop2', 'status' => 'queued', 'details' => ['action' => 'create_from_backup', 'source_type' => 'backup', 'container_id' => 30, 'project' => 'shop', 'backup' => 12, 'target' => 'shop2', 'domain' => 'shop2.example.org']]], 202),
            // Engine: core/app/Lib/Backup/Template/TemplateRestore.php:222-234 (the task a fill answers)
            'engine.example.com/api/projects/empty1/source' => Http::response(['data' => ['id' => 78, 'username' => 'empty1', 'status' => 'queued', 'details' => ['action' => 'fill_from_backup', 'domain' => 'empty1.example.org']]], 202),
        ]);
        $projects = new ProjectsApi($this->engine([EngineFeatures::BACKUP_SOURCE_STORED]));
        $source = StoredBackupsApi::source(30, 'shop', 12);

        $task = $projects->createFromStoredBackup($source, ['name' => 'shop2', 'domain' => 'shop2.example.org'], ['memory_limit' => 1024])->json('data');
        $this->assertSame('shop2.example.org', TaskOutcome::domain(is_array($task) ? $task : []));
        $projects->attachStoredBackup(new EngineProject(EngineConnection::DEFAULT_ID, 'empty1'), $source);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/projects')
            && $request->data()['source'] === $source
            && $request->data()['name'] === 'shop2'
            && $request->data()['domain'] === ['name' => 'shop2.example.org']
            && ($request->data()['limits']['memory'] ?? null) === 1024
            // The site comes back as it was: no WordPress administrator is sent.
            && ! isset($request->data()['source']['wordpress']));
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/api/projects/empty1/source')
            && $request->data() === ['source' => $source]);
    }

    /**
     * Every refusal code of the Engine has words of the panel's own, never the
     * Engine's sentence.
     */
    #[DataProvider('refusals')]
    public function test_every_refusal_code_is_worded(int $status, string $code, string $key): void
    {
        Http::fake([
            // Engine: core/app/Lib/Backup/Stored/StoredBackups.php:111-117 (a refusal names its field and code)
            'engine.example.com/api/projects' => Http::response(['message' => 'Engine words about /home/shop', 'problems' => [['field' => 'source.backup', 'code' => $code, 'message' => 'Engine words about /home/shop']]], $status),
        ]);
        $projects = new ProjectsApi($this->engine([EngineFeatures::BACKUP_SOURCE_STORED]));

        try {
            $projects->createFromStoredBackup(StoredBackupsApi::source(30, 'shop', 12));
            $this->fail('The Engine refused the backup.');
        } catch (EngineRequestException|EngineValidationException $e) {
            $this->assertSame($code, StoredBackupRefusal::code($e));
            $this->assertTrue(StoredBackupFailure::knows($code));
            $this->assertSame(__('client-area::general.'.$key), StoredBackupFailure::refusal($e));
            $this->assertStringNotContainsString('/home/shop', StoredBackupFailure::refusal($e));
        }
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function refusals(): array
    {
        return [
            'stored_backup_not_found' => [422, 'stored_backup_not_found', 'stored_backup_not_found'],
            'manifest_invalid' => [422, 'manifest_invalid', 'stored_manifest_invalid'],
            'manifest_schema_unsupported' => [422, 'manifest_schema_unsupported', 'stored_manifest_schema_unsupported'],
            'backup_not_whole' => [422, 'backup_not_whole', 'stored_backup_not_whole'],
            'manifest_incomplete' => [422, 'manifest_incomplete', 'stored_manifest_incomplete'],
            'backup_items_missing' => [422, 'backup_items_missing', 'stored_backup_items_missing'],
            'source_backup_invalid' => [422, 'source_backup_invalid', 'stored_backup_not_found'],
            'container_not_found' => [422, 'container_not_found', 'stored_store_unreachable'],
            'source_kind_mismatch' => [422, 'source_kind_mismatch', 'stored_other_kind'],
            'database_exists' => [409, 'database_exists', 'stored_database_exists'],
            'project_not_empty' => [409, 'project_not_empty', 'stored_project_not_empty'],
            'project_not_eligible' => [409, 'project_not_eligible', 'stored_project_not_empty'],
            // 409 `backup_key_mismatch` reads with the key's fingerprint: BackupKey\BackupKeysTest.
            'store_unreachable' => [502, 'store_unreachable', 'stored_store_unreachable'],
        ];
    }

    public function test_every_code_the_engine_client_lists_has_words(): void
    {
        foreach (StoredBackupRefusal::ALL as $code) {
            $this->assertTrue(StoredBackupFailure::knows($code), $code);
            $this->assertNotSame(__('client-area::general.stored_backup_failed'), StoredBackupFailure::message($code), $code);
        }
        // A code the panel does not know falls back to the Engine's sentence, without the account's paths.
        $this->assertSame('Something else failed.', StoredBackupFailure::message('unheard_of', 'Something else failed.'));
        $this->assertSame(__('client-area::general.stored_backup_failed'), StoredBackupFailure::message(null));
    }

    public function test_a_failed_task_is_told_by_its_code_and_by_its_wording_without_one(): void
    {
        // Engine: core/app/Models/Task.php:298-305 (markFailed keeps `error` and `error_code`)
        $coded = ['status' => 'failed', 'details' => ['error' => 'Checksum mismatch for files.tar.gz', 'error_code' => 'checksum_mismatch', 'domain' => 'shop2.example.org']];
        $this->assertSame('checksum_mismatch', TaskOutcome::errorCode($coded));
        $this->assertSame('shop2.example.org', TaskOutcome::domain($coded));
        $this->assertSame(__('client-area::general.stored_backup_damaged'), StoredBackupFailure::task($coded));

        foreach (['archive_unsafe' => 'stored_backup_damaged', 'backup_changed' => 'stored_backup_changed', 'stored_backup_not_found' => 'stored_backup_not_found',
            'backup_items_missing' => 'stored_backup_items_missing', 'manifest_invalid' => 'stored_manifest_invalid', 'manifest_schema_unsupported' => 'stored_manifest_schema_unsupported',
            'store_unreachable' => 'stored_store_unreachable', 'container_not_found' => 'stored_store_unreachable', 'project_not_empty' => 'stored_project_not_empty',
            'database_exists' => 'stored_database_exists'] as $code => $key) {
            $this->assertSame(__('client-area::general.'.$key), StoredBackupFailure::task(['details' => ['error' => 'x', 'error_code' => $code]]), $code);
        }

        // An Engine that sends no code: the wording decides, else the sentence without the account's paths.
        $this->assertSame(__('client-area::general.stored_backup_damaged'), StoredBackupFailure::task(['details' => ['error' => 'Checksum mismatch for files.tar.gz']]));
        $this->assertSame(__('client-area::general.stored_backup_changed'), StoredBackupFailure::task(['details' => ['error' => "Backup 12 of 'shop' changed since this task was queued; it was not restored."]]));
        $this->assertSame('The disk is full.', StoredBackupFailure::task(['details' => ['error' => 'The disk is full.']]));
        $this->assertNull(StoredBackupFailure::task(['details' => []]));
        $this->assertNull(TaskOutcome::errorCode(['details' => ['error' => 'x']]));
    }

    public function test_a_template_task_is_told_by_its_code_too(): void
    {
        $this->assertSame(__('client-area::general.template_damaged'), TemplateInstallFailure::task('anything', 'checksum_mismatch'));
        $this->assertSame(__('client-area::general.template_changed'), TemplateInstallFailure::task('anything', 'template_changed'));
        $this->assertSame(__('client-area::general.template_missing'), TemplateInstallFailure::task('anything', 'template_not_found'));
        $this->assertSame(__('client-area::general.template_schema_unsupported'), TemplateInstallFailure::task('anything', 'manifest_schema_unsupported'));
        $this->assertSame(__('client-area::general.template_store_unreachable'), TemplateInstallFailure::task('anything', 'store_unreachable'));
        // A template that lost a file fails in the task, without a code.
        $this->assertSame(__('client-area::general.template_damaged'), TemplateInstallFailure::task('Backup object not found: templates/shop/files.tar.gz'));
        // The wording still decides without a code, and an unknown code leaves the sentence.
        $this->assertSame(__('client-area::general.template_damaged'), TemplateInstallFailure::task('Checksum mismatch for files.tar.gz'));
        $this->assertSame('The disk is full.', TemplateInstallFailure::task('The disk is full.', 'unheard_of'));
        $this->assertNull(TemplateInstallFailure::task(null));
    }

    public function test_why_a_store_cannot_be_shared_is_worded(): void
    {
        $this->assertSame(__('client-area::general.other_server_local'), StoredBackupFailure::crossServer(new CrossServerRefusal(CrossServerRefusal::LOCAL_STORE)));
        $this->assertSame(__('client-area::general.other_server_engine_outdated'), StoredBackupFailure::crossServer(new CrossServerRefusal(CrossServerRefusal::ENGINE_OUTDATED)));
        $this->assertStringStartsWith(
            __('client-area::general.other_server_store_unreachable'),
            StoredBackupFailure::crossServer(new CrossServerRefusal(CrossServerRefusal::STORE_UNREACHABLE, 'Frankfurt: access denied')),
        );
    }

    public function test_the_note_names_what_was_left_out_and_what_was_set_again(): void
    {
        $note = StoredBackupFailure::note(['certificates', 'ftp_logins'], ['php_version' => '8.3', 'cron_jobs' => 2, 'extra_domains' => ['blog.example.org']]);

        $this->assertStringContainsString('SSL certificates, FTP and SFTP accounts', $note);
        $this->assertStringNotContainsString('cron jobs,', $note);
        $this->assertStringContainsString('PHP 8.3', $note);
        $this->assertStringContainsString('cron jobs (2)', $note);
        $this->assertStringContainsString('blog.example.org', $note);
        // Before the restore ran, or without a readable manifest: the general reminder.
        $this->assertSame(__('client-area::general.restored_elsewhere_note_general'), StoredBackupFailure::note([]));
        // Everything the project had was set again.
        $this->assertSame(__('client-area::general.restored_elsewhere_note_complete'), StoredBackupFailure::note([], ['php_version' => null, 'cron_jobs' => 0, 'extra_domains' => []]));
    }
}
