<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PharData;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * `panel:import-1x` against a small 1.9.x export: one Engine server with two
 * accounts (one holding a staging copy), a cPanel server, their services and
 * the panel-owned rows around them. The paid tables it fills are created here
 * as the paid packages' migrations create them, so it runs in every edition.
 */
class Import1xTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private string $dir;

    private Encrypter $oldKey;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.providers.admins.model' => 'PanelAlpha\\AdminAreaController\\Models\\Admin']);
        $this->createPaidTables();
        $this->oldKey = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $this->dir = sys_get_temp_dir().'/import-1x-test-'.bin2hex(random_bytes(4));
        $this->writeExport();
        DB::table('engines')->insert(['id' => 1, 'name' => 'This server', 'api_url' => 'https://'.TestNetwork::public().':2011/api', 'is_default' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_imports_the_engine_server_its_services_and_projects_with_their_ids(): void
    {
        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertSame([1], DB::table('engines')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([10, 11], DB::table('services')->pluck('id')->all());
        $this->assertSame([1], DB::table('services')->distinct()->pluck('engine_id')->all());
        $projects = DB::table('applications')->orderBy('id')->get();
        $this->assertSame([5, 6], $projects->pluck('id')->all());
        $this->assertSame(['blogsite', 'shopsite'], $projects->pluck('engine_username')->all());
        $this->assertSame([10, 11], $projects->pluck('service_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame('Jane Doe', DB::table('users')->where('id', 2)->value('name'));
    }

    /**
     * The single-server panel 1.x puts every site on its one default service and gives each site its own owner
     * (applications.user_id). Here a project belongs to its service's owner, so the site moves to a service of
     * its owner: a copy of the old one, and that user sees it in the client area as in 1.x.
     */
    public function test_a_site_owned_by_another_user_than_its_services_owner_moves_to_a_service_of_that_user(): void
    {
        $this->mapRows('server_accounts', static fn (array $row): array => $row['id'] === 21 ? ['service_id' => 10] + $row : $row);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertSame(10, (int) DB::table('applications')->where('id', 5)->value('service_id'));
        $shop = (int) DB::table('applications')->where('id', 6)->value('service_id');
        $this->assertNotContains($shop, [10, 11, 12]);
        $service = DB::table('services')->where('id', $shop)->first();
        $this->assertNotNull($service);
        $this->assertSame(2, (int) $service->user_id);
        $this->assertSame(1, (int) $service->plan_id);
        $this->assertSame(1, (int) $service->engine_id);
        $this->assertSame('active', $service->status);
    }

    /**
     * 1.x keeps a row with frequency `never` and no cron for a site whose automatic backups are off: the project
     * keeps them off, and the import does not report a schedule the Engine refused.
     */
    public function test_automatic_backups_that_were_off_stay_off_and_are_not_reported_as_lost(): void
    {
        $this->addTable('automatic_backups', [
            ['id' => 1, 'application_id' => 5, 'frequency' => 'never', 'cron_frequency' => '', 'created_at' => '2026-01-03 00:00:00', 'updated_at' => '2026-01-03 00:00:00'],
        ]);
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/User/BackupScheduleController.php:107 -> destroy (the import deletes
        // the schedule of a site whose backups were off); the wildcard answers the import's other Engine calls.
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $report = (array) json_decode(File::get(storage_path('app/import-1x-report.json')), true);
        $this->assertSame([], array_values(array_filter((array) ($report['not_carried'] ?? []), static fn ($line): bool => str_contains((string) $line, 'Automatic backups'))), json_encode($report['not_carried'] ?? []));
        Http::assertSent(static fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), 'blogsite/backup-schedule'));
        Http::assertNotSent(static fn ($request): bool => $request->method() === 'PUT' && str_contains($request->url(), 'backup-schedule'));
    }

    /**
     * The old panel's own archives (`backups`) are not rows of this panel: the Engine lists only the backups it makes.
     * Each one is named in the report with where it stays, so it is not lost without a word.
     */
    public function test_the_old_panels_backups_are_named_in_the_report(): void
    {
        $this->addTable('backups', [
            ['id' => 3, 'application_id' => 5, 'container_id' => null, 'type' => 'manual', 'directory' => true, 'database' => true, 'note' => 'before the update', 'mode' => 'full', 'created_at' => '2026-01-05 03:15:00', 'updated_at' => '2026-01-05 03:15:00'],
            ['id' => 4, 'application_id' => 6, 'container_id' => null, 'type' => 'automatic', 'directory' => true, 'database' => true, 'note' => '', 'mode' => 'full', 'created_at' => '2026-01-06 03:15:00', 'updated_at' => '2026-01-06 03:15:00'],
        ]);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $report = (array) json_decode(File::get(storage_path('app/import-1x-report.json')), true);
        $lines = array_values(array_filter((array) $report['not_carried'], static fn (string $line): bool => str_starts_with($line, 'Backup #')));
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('Backup #3 (manual full) of project #5 "Blog" (blog.example.com) (2026-01-05 03:15:00, before the update)', $lines[0]);
        $this->assertStringContainsString('the archive stays in the account\'s home in its backups directory', $lines[0]);

        $this->assertSame(2, $report['tables']['backups']['exported']);
        $this->assertSame(0, $report['tables']['backups']['imported']);
        $this->assertStringContainsString('backups directory', $report['tables']['backups']['note']);
    }

    /**
     * A backup of a project the import did not carry is covered by that project's own line, not by a second one.
     */
    public function test_a_backup_of_a_project_that_was_not_imported_is_not_named_again(): void
    {
        $this->addTable('backups', [
            ['id' => 5, 'application_id' => 7, 'container_id' => null, 'type' => 'manual', 'directory' => true, 'database' => true, 'note' => '', 'mode' => 'full', 'created_at' => '2026-01-05 03:15:00', 'updated_at' => '2026-01-05 03:15:00'],
        ]);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $report = (array) json_decode(File::get(storage_path('app/import-1x-report.json')), true);
        $this->assertSame([], array_values(array_filter((array) $report['not_carried'], static fn (string $line): bool => str_starts_with($line, 'Backup #'))));
    }

    /**
     * 1.x `ssl_logs.ssl_order_id` has no foreign key, so a log outlives its order; and an order of a project not
     * imported is not imported either. Here a log needs its order (`cascadeOnDelete`): such logs are left out and
     * named in the report, not refused with the whole import.
     */
    public function test_rows_pointing_at_a_row_that_does_not_exist_are_left_out_and_reported(): void
    {
        $this->createSslTables();
        $order = ['user_id' => 1, 'user_domain' => 'blog.example.com', 'provider_id' => 1, 'remote_order_id' => null, 'status' => 'finished', 'status_message' => null, 'domains' => ['blog.example.com'], 'details' => null, 'created_at' => '2026-01-05 00:00:00', 'updated_at' => '2026-01-05 00:00:00'];
        $this->addTable('ssl_orders', [
            ['id' => 1, 'server_account_id' => 20, ...$order],
            ['id' => 2, 'server_account_id' => 22, ...$order],
        ]);
        $log = ['action' => 'request', 'request' => '{}', 'response' => '{}', 'time' => 0.5, 'created_at' => '2026-01-05 00:00:00', 'updated_at' => '2026-01-05 00:00:00'];
        $this->addTable('ssl_logs', [
            ['id' => 1, 'ssl_order_id' => 99, ...$log],
            ['id' => 2, 'ssl_order_id' => 1, ...$log],
            ['id' => 3, 'ssl_order_id' => 2, ...$log],
        ]);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertSame([1], DB::table('ssl_orders')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([2], DB::table('ssl_logs')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $report = (array) json_decode(File::get(storage_path('app/import-1x-report.json')), true);
        $this->assertSame(['exported' => 3, 'imported' => 1, 'note' => '2 rows of ssl_orders rows that do not exist not imported; 1 rows read back identical'], ((array) $report['tables'])['ssl_logs']);
    }

    public function test_a_nullable_link_to_a_row_that_does_not_exist_is_cleared(): void
    {
        $this->createSslTables();
        Schema::create('ssl_order_notes', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('ssl_order_id')->nullable()->constrained('ssl_orders')->nullOnDelete();
            $t->string('note');
        });
        $this->addTable('ssl_orders', []);
        $this->addTable('ssl_order_notes', [['id' => 1, 'ssl_order_id' => 99, 'note' => 'kept']]);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertSame([['id' => 1, 'ssl_order_id' => null, 'note' => 'kept']], DB::table('ssl_order_notes')->get()->map(fn ($r) => ['id' => (int) $r->id, 'ssl_order_id' => $r->ssl_order_id, 'note' => $r->note])->all());
        $report = (array) json_decode(File::get(storage_path('app/import-1x-report.json')), true);
        $this->assertSame('1 links to ssl_orders rows that do not exist cleared; 1 rows read back identical', ((array) ((array) $report['tables'])['ssl_order_notes'])['note']);
    }

    public function test_reads_an_export_of_a_panel_older_than_1_9(): void
    {
        $this->dropColumns('applications', ['type']);
        $this->dropColumns('servers', ['assigned_user_id']);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertSame([5, 6], DB::table('applications')->orderBy('id')->pluck('id')->all());
        $this->assertSame(['wordpress'], DB::table('applications')->distinct()->pluck('type')->all());
    }

    public function test_reports_what_has_no_place_here(): void
    {
        $this->artisan('panel:import-1x', ['export' => $this->dir])
            ->expectsOutputToContain('Server #3 "cPanel box" (cpanel)')
            ->expectsOutputToContain('Service #12 (user #1, plan #2)')
            ->expectsOutputToContain('Project #7 "Old cPanel site"')
            ->expectsOutputToContain('Project #8 "(staging) Blog" (staging.blog.example.com): a staging copy inside the account of project #5')
            ->assertSuccessful();

        $this->assertFalse(DB::table('services')->where('id', 12)->exists());
        $this->assertFalse(DB::table('applications')->whereIn('id', [7, 8])->exists());
        $this->assertNull(DB::table('activity_logs')->where('id', 2)->value('application_id'));
    }

    /**
     * Only Multi Server Business serves cPanel, DirectAdmin, Plesk and WP Cloud servers (edition-multi's
     * `control_panel_accounts`): here each is refused by name, with what goes with it, and the rest is imported.
     */
    public function test_a_panel_without_multi_refuses_a_control_panel_server_by_name(): void
    {
        $this->artisan('panel:import-1x', ['export' => $this->dir])
            ->expectsOutputToContain('Server #3 "cPanel box" (cpanel): refused, only a Multi Server Business panel manages cPanel, DirectAdmin, Plesk and WP Cloud servers; its accounts, projects and services are not imported')
            ->assertSuccessful();

        $this->assertSame([1], DB::table('engines')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertFalse(Schema::hasTable('control_panel_accounts'));
        $report = (array) json_decode(File::get(storage_path('app/import-1x-report.json')), true);
        $this->assertSame(['exported' => 2, 'imported' => 1], array_intersect_key($report['tables']['servers'], ['exported' => 0, 'imported' => 0]));
    }

    /**
     * A 1.x account still pending on the server has no username. Its site has no Engine project to point at, and
     * an empty `engine_username` would make every call for it address the Engine's list of all projects, so the
     * site is reported, not carried.
     */
    public function test_a_site_whose_hosting_account_has_no_username_is_reported_not_carried(): void
    {
        $this->mapRows('server_accounts', static fn (array $row): array => $row['id'] === 21 ? ['username' => null] + $row : $row);

        $this->artisan('panel:import-1x', ['export' => $this->dir])
            ->expectsOutputToContain('Project #6 "Shop" (shop.example.com): its hosting account was never created on the server (no username)')
            ->assertSuccessful();

        $this->assertSame([5], DB::table('applications')->pluck('id')->all());
        $this->assertFalse(DB::table('applications')->where('engine_username', '')->exists());
    }

    /**
     * The Admin Area's "You have not completed the initial setup with our Wizard" banner hangs on
     * `flag.configuration_missing`, which only the wizard's last step clears. A panel that arrives with its
     * projects from 1.x is set up and must not be sent through the wizard. The value is the one
     * that step stores: '' (admin-area-controller `HomePayload::flag()` reads anything but '' and '0' as on).
     */
    public function test_an_import_clears_the_admin_areas_first_run_banner(): void
    {
        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertSame('', DB::table('settings')->where('name', 'flag.configuration_missing')->value('value'));
    }

    public function test_re_encrypts_two_factor_secrets_with_this_panels_key(): void
    {
        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $stored = (string) DB::table('users')->where('id', 1)->value('two_factor_secret');
        $this->assertSame('JBSWY3DPEHPK3PXP', Crypt::decrypt($stored));
    }

    public function test_renames_the_admin_morph_class_and_keeps_template_keys(): void
    {
        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertSame('PanelAlpha\\AdminAreaController\\Models\\Admin', DB::table('notifications')->where('id', 'n-admin')->value('notifiable_type'));
        $this->assertSame('App\\Models\\User', DB::table('notifications')->where('id', 'n-user')->value('notifiable_type'));
    }

    public function test_keeps_this_installs_urls_and_carries_branding(): void
    {
        DB::table('settings')->insert(['name' => 'userapp.url', 'value' => 'https://new.example.com']);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertSame('https://new.example.com', DB::table('settings')->where('name', 'userapp.url')->value('value'));
        $this->assertSame('Acme Hosting', DB::table('settings')->where('name', 'userapp.name')->value('value'));
        $this->assertSame(['colors' => ['base' => '#44AA92']], json_decode((string) DB::table('settings')->where('name', 'userapp.branding')->value('value'), true));
    }

    public function test_keeps_the_1x_licence_key_for_the_licence_move_only(): void
    {
        // The Admin Area's table (admin-area-controller), as its migration creates it, where this edition has none.
        if (! Schema::hasTable('system_settings')) {
            Schema::create('system_settings', function (Blueprint $t): void {
                $t->id();
                $t->string('name')->unique();
                $t->text('value');
                $t->timestamps();
            });
        }

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        // 2.X is keyless: the 1.x key waits for the Admin Area's claim-v1, it is not
        // this panel's licence key; the 1.x local key means nothing here.
        $this->assertSame('TESTKEY0000000000000000000000001', DB::table('system_settings')->where('name', 'licensekey_v1')->value('value'));
        $this->assertNull(DB::table('system_settings')->where('name', 'licensekey')->value('value'));
        $this->assertNull(DB::table('system_settings')->where('name', 'localkey')->value('value'));
    }

    public function test_dns_manager_for_whmcs_hidden_by_1_6_is_shown(): void
    {
        if (! Schema::hasTable('integrations')) {
            Schema::create('integrations', function (Blueprint $t): void {
                $t->id();
                $t->string('name');
                $t->string('slug')->unique();
                $t->string('type');
                $t->json('interfaces');
                $t->boolean('enabled')->default(false);
                $t->json('config');
                $t->boolean('default')->default(false);
                $t->boolean('hidden')->default(false);
                $t->timestamps();
            });
        }
        $row = ['interfaces' => [], 'enabled' => true, 'config' => [], 'default' => false, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'];
        $this->addTable('integrations', [
            ['id' => 1, 'name' => 'DNS Manager For WHMCS', 'slug' => 'dns-manager-for-whmcs', 'type' => 'App\\Lib\\Integrations\\DnsServers\\DnsManagerForWhmcs', 'hidden' => true] + $row,
            ['id' => 2, 'name' => 'Fastly', 'slug' => 'fastly', 'type' => 'App\\Lib\\Integrations\\CdnProviders\\Fastly', 'hidden' => true] + $row,
        ]);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertFalse((bool) DB::table('integrations')->where('slug', 'dns-manager-for-whmcs')->value('hidden'));
        $this->assertTrue((bool) DB::table('integrations')->where('slug', 'fastly')->value('hidden'));
    }

    /**
     * Every 1.x user has `reseller_settings.email.smtp_password` in their config, empty unless a reseller filled it: the
     * import must not report the key's presence as a password it carries unsealed.
     */
    public function test_a_reseller_without_a_stored_smtp_password_is_not_reported(): void
    {
        $this->addUsersConfig([
            1 => self::userConfig(true, null),
            2 => self::userConfig(false, ''),
        ]);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $this->assertSame([], $this->notCarriedMatching('SMTP password'));
    }

    public function test_a_stored_reseller_smtp_password_is_reported_once(): void
    {
        $this->addUsersConfig([
            1 => self::userConfig(true, 's3cret-from-1x'),
            2 => self::userConfig(false, ''),
        ]);

        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();

        $lines = $this->notCarriedMatching('SMTP password');
        $this->assertCount(1, $lines);
        $this->assertStringContainsString("1 reseller's SMTP password", (string) $lines[0]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function userConfig(bool $reseller, ?string $smtpPassword): array
    {
        return [
            'is_test_user' => false,
            'is_ss_default' => false,
            'is_reseller' => $reseller,
            'billing_config' => [],
            'reseller_settings' => [
                'brand_name' => null,
                'domain' => null,
                'theme' => null,
                'email' => [
                    'from_name' => null,
                    'from_email' => null,
                    'copy_to' => null,
                    'blind_copy_to' => null,
                    'smtp_host' => null,
                    'smtp_port' => null,
                    'smtp_username' => null,
                    'smtp_password' => $smtpPassword,
                    'smtp_ssl_type' => null,
                ],
            ],
        ];
    }

    /**
     * The `users.config` column of a paid panel (edition-pro's migration) and a config per user id.
     *
     * @param  array<int, array<string, mixed>>  $configs
     */
    private function addUsersConfig(array $configs): void
    {
        if (! Schema::hasColumn('users', 'config')) {
            Schema::table('users', function (Blueprint $t): void {
                $t->json('config')->nullable();
            });
        }
        $this->mapRows('users', static fn (array $row): array => isset($configs[(int) $row['id']])
            ? ['config' => json_encode($configs[(int) $row['id']], JSON_THROW_ON_ERROR)] + $row
            : $row);
    }

    /**
     * @return list<string>
     */
    private function notCarriedMatching(string $needle): array
    {
        $report = (array) json_decode(File::get(storage_path('app/import-1x-report.json')), true);

        return array_values(array_filter(
            array_map(static fn (mixed $line): string => (string) $line, (array) ($report['not_carried'] ?? [])),
            static fn (string $line): bool => str_contains($line, $needle),
        ));
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $this->artisan('panel:import-1x', ['export' => $this->dir, '--dry-run' => true])
            ->expectsOutputToContain('Dry run: would import')
            ->assertSuccessful();

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('applications')->count());
    }

    public function test_refuses_a_panel_that_already_has_users_unless_forced(): void
    {
        DB::table('users')->insert(['id' => 9, 'name' => 'Existing', 'email' => 'existing@example.com', 'password' => 'x']);

        $this->artisan('panel:import-1x', ['export' => $this->dir])
            ->expectsOutputToContain('this panel already has users')
            ->assertFailed();
        $this->assertSame([9], DB::table('users')->pluck('id')->all());

        $this->artisan('panel:import-1x', ['export' => $this->dir, '--force' => true])->assertSuccessful();
        $this->assertSame([1, 2], DB::table('users')->orderBy('id')->pluck('id')->all());
    }

    public function test_a_second_run_with_force_gives_the_same_result(): void
    {
        $this->artisan('panel:import-1x', ['export' => $this->dir])->assertSuccessful();
        $first = DB::table('applications')->orderBy('id')->get(['id', 'engine_id', 'engine_username', 'service_id'])->toArray();

        $this->artisan('panel:import-1x', ['export' => $this->dir, '--force' => true])->assertSuccessful();

        $this->assertEquals($first, DB::table('applications')->orderBy('id')->get(['id', 'engine_id', 'engine_username', 'service_id'])->toArray());
        $this->assertSame(1, DB::table('engines')->count());
    }

    public function test_the_panels_own_engine_is_matched_by_the_address_its_system_info_reports(): void
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/SystemController.php:69
        Http::fake(['engine.example.com/api/system/info' => Http::response(['data' => ['default_ipv4' => TestNetwork::public()]])]);
        DB::table('engines')->where('id', 1)->update(['api_url' => null]);

        $this->artisan('panel:import-1x', ['export' => $this->dir])
            ->doesntExpectOutputToContain('added as a new Engine')
            ->assertSuccessful();

        $this->assertSame([1], DB::table('engines')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(2, DB::table('applications')->where('engine_id', 1)->count());
    }

    public function test_an_unmatched_engine_server_becomes_a_new_engine_where_multi_is_installed(): void
    {
        DB::table('engines')->where('id', 1)->update(['api_url' => 'https://'.TestNetwork::public2().':2011/api']);

        $this->artisan('panel:import-1x', ['export' => $this->dir])
            ->expectsOutputToContain('added as a new Engine (https://'.TestNetwork::public().':2011/api)')
            ->assertSuccessful();

        $engine = DB::table('engines')->where('id', '!=', 1)->first();
        $this->assertNotNull($engine);
        $this->assertSame('1|old-engine-token', Crypt::decryptString((string) $engine->api_token));
        $this->assertSame([(int) $engine->id], DB::table('services')->distinct()->pluck('engine_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_an_unmatched_engine_server_is_refused_without_multi_and_can_be_named(): void
    {
        Schema::drop('server_group_engine');
        DB::table('engines')->where('id', 1)->update(['api_url' => 'https://'.TestNetwork::public2().':2011/api']);

        $this->artisan('panel:import-1x', ['export' => $this->dir])
            ->expectsOutputToContain('pass --engine=2=<engine id>')
            ->assertFailed();
        $this->artisan('panel:import-1x', ['export' => $this->dir, '--engine' => ['2=1']])->assertSuccessful();
        $this->assertSame(2, DB::table('applications')->where('engine_id', 1)->count());
    }

    public function test_reads_the_tar_gz_export_1x_sh_writes_and_removes_what_it_unpacked(): void
    {
        // Build from a parent folder that holds only the export: PharData walks the whole parent, so a shared
        // /tmp with an unreadable entry (another user's folder) would throw "Permission denied".
        $parent = sys_get_temp_dir().'/import-1x-tar-'.bin2hex(random_bytes(4));
        File::copyDirectory($this->dir, $parent.'/'.basename($this->dir));
        $archive = $this->dir.'.tar';
        (new PharData($archive))->buildFromDirectory($parent, '/'.preg_quote(basename($this->dir), '/').'/');
        File::deleteDirectory($parent);
        (new PharData($archive))->compress(\Phar::GZ);
        $before = glob(storage_path('app/import-1x/*')) ?: [];

        $this->artisan('panel:import-1x', ['export' => $archive.'.gz'])->assertSuccessful();

        $this->assertSame(2, DB::table('applications')->count());
        $this->assertSame($before, glob(storage_path('app/import-1x/*')) ?: []);
        @unlink($archive);
        @unlink($archive.'.gz');
    }

    private function writeExport(): void
    {
        $tables = [
            'servers' => [
                ['id' => 2, 'assigned_user_id' => null, 'name' => 'Engine box', 'type' => 'panelalpha', 'connection_config' => ['api_url' => 'https://'.TestNetwork::public().':2011/api', 'api_token' => '1|old-engine-token'], 'details' => ['hostname' => 'engine.example.com', 'ip_addresses' => ['ipv4' => [TestNetwork::public()]]], 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
                ['id' => 3, 'assigned_user_id' => null, 'name' => 'cPanel box', 'type' => 'cpanel', 'connection_config' => ['url' => 'https://cpanel.example.com:2087/'], 'details' => [], 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
            ],
            'server_accounts' => [
                ['id' => 20, 'server_id' => 2, 'username' => 'blogsite', 'service_id' => 10, 'deleted_at' => null],
                ['id' => 21, 'server_id' => 2, 'username' => 'shopsite', 'service_id' => 11, 'deleted_at' => null],
                ['id' => 22, 'server_id' => 3, 'username' => 'cpuser', 'service_id' => 12, 'deleted_at' => null],
            ],
            'plans' => [
                ['id' => 1, 'name' => 'Engine plan', 'application_limit' => 3, 'server_type' => 'panelalpha', 'server_id' => 0],
                ['id' => 2, 'name' => 'cPanel plan', 'application_limit' => 3, 'server_type' => 'cpanel', 'server_id' => 0],
            ],
            'services' => [
                ['id' => 10, 'user_id' => 1, 'plan_id' => 1, 'domain' => null, 'status' => 'active', 'config' => ['is_trial' => false], 'created_at' => '2026-01-02 00:00:00', 'updated_at' => '2026-01-02 00:00:00', 'deleted_at' => null],
                ['id' => 11, 'user_id' => 2, 'plan_id' => 1, 'domain' => null, 'status' => 'active', 'config' => [], 'created_at' => '2026-01-02 00:00:00', 'updated_at' => '2026-01-02 00:00:00', 'deleted_at' => null],
                ['id' => 12, 'user_id' => 1, 'plan_id' => 2, 'domain' => null, 'status' => 'active', 'config' => [], 'created_at' => '2026-01-02 00:00:00', 'updated_at' => '2026-01-02 00:00:00', 'deleted_at' => null],
            ],
            'applications' => [
                ['id' => 5, 'user_id' => 1, 'server_account_id' => 20, 'type' => 'wordpress', 'name' => 'Blog', 'domain' => 'blog.example.com', 'status' => 'active', 'staging' => null, 'created_at' => '2026-01-03 00:00:00', 'updated_at' => '2026-01-03 00:00:00', 'deleted_at' => null],
                ['id' => 6, 'user_id' => 2, 'server_account_id' => 21, 'type' => 'wordpress', 'name' => 'Shop', 'domain' => 'shop.example.com', 'status' => 'active', 'staging' => null, 'created_at' => '2026-01-03 00:00:00', 'updated_at' => '2026-01-03 00:00:00', 'deleted_at' => null],
                ['id' => 7, 'user_id' => 1, 'server_account_id' => 22, 'type' => 'wordpress', 'name' => 'Old cPanel site', 'domain' => 'cp.example.com', 'status' => 'active', 'staging' => null, 'created_at' => '2026-01-03 00:00:00', 'updated_at' => '2026-01-03 00:00:00', 'deleted_at' => null],
                ['id' => 8, 'user_id' => 1, 'server_account_id' => 20, 'type' => 'wordpress', 'name' => '(staging) Blog', 'domain' => 'staging.blog.example.com', 'status' => 'active', 'staging' => 5, 'created_at' => '2026-01-03 00:00:00', 'updated_at' => '2026-01-03 00:00:00', 'deleted_at' => null],
            ],
            'users' => [
                ['id' => 1, 'name' => 'John Smith', 'first_name' => 'John', 'last_name' => 'Smith', 'email' => 'john@example.com', 'password' => '$2y$10$abcdefghijklmnopqrstuuJ8Zt0hJ7rG2Hn2mF5m0Zk1pQ4e4D3Qa', 'two_factor_secret' => $this->oldKey->encrypt('JBSWY3DPEHPK3PXP'), 'social_auth' => [], 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'deleted_at' => null],
                ['id' => 2, 'name' => null, 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.com', 'password' => '$2y$10$abcdefghijklmnopqrstuuJ8Zt0hJ7rG2Hn2mF5m0Zk1pQ4e4D3Qa', 'two_factor_secret' => null, 'social_auth' => null, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'deleted_at' => null],
            ],
            'settings' => [
                ['id' => 1, 'name' => 'userapp.name', 'value' => 'Acme Hosting', 'type' => null, 'created_at' => null, 'updated_at' => null],
                ['id' => 2, 'name' => 'userapp.url', 'value' => 'https://old.example.com', 'type' => null, 'created_at' => null, 'updated_at' => null],
            ],
            'branding_settings' => [
                ['id' => 1, 'name' => 'userapp', 'value' => ['colors' => ['base' => '#44AA92']], 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
            ],
            'notifications' => [
                ['id' => 'n-admin', 'type' => 'App\\Notifications\\Admin\\System\\QueueTaskFailed', 'notifiable_type' => 'App\\Models\\Admin', 'notifiable_id' => 1, 'data' => ['x' => 1], 'read_at' => null, 'created_at' => '2026-01-04 00:00:00', 'updated_at' => '2026-01-04 00:00:00'],
                ['id' => 'n-user', 'type' => 'App\\Notifications\\User\\Instance\\InstanceInstallationFinished', 'notifiable_type' => 'App\\Models\\User', 'notifiable_id' => 1, 'data' => ['x' => 2], 'read_at' => null, 'created_at' => '2026-01-04 00:00:00', 'updated_at' => '2026-01-04 00:00:00'],
            ],
            'activity_logs' => [
                ['id' => 1, 'application_id' => 5, 'action' => 'user.instance.create'],
                ['id' => 2, 'application_id' => 7, 'action' => 'user.instance.create'],
            ],
            'sessions' => [['id' => 's1', 'payload' => 'x']],
            'system_settings' => [
                ['id' => 1, 'name' => 'licensekey', 'value' => 'TESTKEY0000000000000000000000001', 'created_at' => null, 'updated_at' => null],
                ['id' => 2, 'name' => 'localkey', 'value' => 'v1-local-key', 'created_at' => null, 'updated_at' => null],
            ],
        ];
        File::ensureDirectoryExists($this->dir.'/tables');
        $rows = [];
        foreach ($tables as $table => $records) {
            File::put($this->dir."/tables/{$table}.jsonl", implode("\n", array_map(static fn (array $r): string => json_encode($r, JSON_THROW_ON_ERROR), $records))."\n");
            $rows[$table] = count($records);
        }
        File::put($this->dir.'/manifest.json', json_encode([
            'format' => 1,
            'source' => 'panelalpha-1.x',
            'app_key' => 'base64:'.base64_encode($this->oldKey->getKey()),
            'revision' => 'test',
            'rows' => $rows,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<string>  $columns
     */
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function addTable(string $table, array $rows): void
    {
        File::put($this->dir."/tables/{$table}.jsonl", implode("\n", array_map(static fn (array $r): string => json_encode($r, JSON_THROW_ON_ERROR), $rows))."\n");
        $manifest = (array) json_decode(File::get($this->dir.'/manifest.json'), true);
        $manifest['rows'][$table] = count($rows);
        File::put($this->dir.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $map
     */
    private function mapRows(string $table, callable $map): void
    {
        $file = $this->dir."/tables/{$table}.jsonl";
        $lines = array_filter(explode("\n", File::get($file)));
        $rows = array_map(static fn (string $line): string => json_encode($map((array) json_decode($line, true)), JSON_THROW_ON_ERROR), $lines);
        File::put($file, implode("\n", $rows)."\n");
    }

    private function dropColumns(string $table, array $columns): void
    {
        $file = $this->dir."/tables/{$table}.jsonl";
        $lines = array_filter(explode("\n", File::get($file)));
        $rows = array_map(static fn (string $line): string => json_encode(array_diff_key((array) json_decode($line, true), array_flip($columns)), JSON_THROW_ON_ERROR), $lines);
        File::put($file, implode("\n", $rows)."\n");
    }

    /**
     * admin-area-controller's SSL order tables, as its migration creates them, where this edition does not have them.
     */
    private function createSslTables(): void
    {
        if (! Schema::hasTable('ssl_orders')) {
            Schema::create('ssl_orders', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('user_id')->nullable()->index();
                $t->unsignedBigInteger('server_account_id')->index();
                $t->string('user_domain');
                $t->unsignedBigInteger('provider_id');
                $t->string('remote_order_id')->nullable();
                $t->string('status');
                $t->text('status_message')->nullable();
                $t->json('domains')->nullable();
                $t->json('details')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('ssl_logs')) {
            Schema::create('ssl_logs', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('ssl_order_id')->constrained('ssl_orders')->cascadeOnDelete();
                $t->string('action');
                $t->text('request')->nullable();
                $t->text('response')->nullable();
                $t->float('time')->default(0);
                $t->timestamps();
            });
        }
    }

    /**
     * The tables the paid packages add (edition-pro, edition-multi), as their
     * migrations create them, where this edition does not have them.
     */
    private function createPaidTables(): void
    {
        if (! Schema::hasTable('engines')) {
            Schema::create('engines', function (Blueprint $t): void {
                $t->id();
                $t->string('name');
                $t->string('api_url')->nullable();
                $t->text('api_token')->nullable();
                $t->text('api_ca')->nullable();
                $t->boolean('is_default')->default(false);
                $t->unsignedBigInteger('assigned_user_id')->nullable();
                $t->json('details')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('plans')) {
            Schema::create('plans', function (Blueprint $t): void {
                $t->id();
                $t->string('name');
                $t->integer('application_limit')->default(0);
                $t->string('server_type')->default('panelalpha');
                $t->unsignedBigInteger('server_id')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        if (! Schema::hasTable('services')) {
            Schema::create('services', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
                $t->foreignId('engine_id')->constrained('engines')->restrictOnDelete();
                $t->string('domain')->nullable();
                $t->string('status')->default('active');
                $t->json('config')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        if (! Schema::hasColumn('applications', 'service_id')) {
            Schema::table('applications', function (Blueprint $t): void {
                $t->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            });
        }
        if (! Schema::hasTable('server_group_engine')) {
            Schema::create('server_group_engine', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('server_group_id');
                $t->unsignedBigInteger('engine_id');
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('activity_logs')) {
            Schema::create('activity_logs', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('application_id')->nullable();
                $t->string('action')->nullable();
            });
        }
    }
}
