<?php

namespace App\Support\Import1x;

use App\Models\Setting;
use App\Support\EngineSystemInfo;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use RuntimeException;
use Throwable;

/**
 * Loads a PanelAlpha 1.9.x export into this panel's database in one
 * transaction. Rows keep their ids, so every reference between them survives.
 * A `panelalpha` server becomes an `engines` row, a project the `applications`
 * mirror row keyed by the old account's username, and encrypted columns are
 * re-encrypted with this panel's key; what has no counterpart is reported.
 * On a Multi panel a cPanel, DirectAdmin, Plesk or WP Cloud server becomes an
 * `engines` row of its type and its hosting accounts `control_panel_accounts`.
 */
final class Importer
{
    private const string OLD_ADMIN_CLASS = 'App\\Models\\Admin';

    /** The 1.x control-panel server types, which only edition-multi serves (`control_panel_accounts`). */
    private const array CONTROL_PANEL_TYPES = ['cpanel' => 'cPanel', 'directadmin' => 'DirectAdmin', 'plesk' => 'Plesk', 'wp-cloud' => 'WP Cloud'];

    /**
     * 1.x server details that belong to the old host: WP Cloud's key file path
     * and webhook key. This panel makes its own WP Cloud key on first use.
     */
    private const array OLD_HOST_DETAILS = ['private_key', 'webhook_hmac_key'];

    /** Runtime state of the old panel, never imported. */
    private const array SKIPPED = [
        'migrations' => 'the old schema',
        'sessions' => 'sign-ins of the old panel',
        'cache' => 'runtime cache',
        'cache_locks' => 'runtime cache',
        'jobs' => 'the old queue',
        'failed_jobs' => 'the old queue',
        'job_batches' => 'the old queue',
        'password_resets' => 'short-lived tokens',
        'admin_password_resets' => 'short-lived tokens',
        'sso_tokens' => 'short-lived tokens',
        'tasks' => 'tasks are the Engine\'s in this panel',
        'websockets_statistics_entries' => 'runtime statistics',
        'connection_logs' => 'runtime log',
    ];

    /** Rebuilt by the methods below rather than copied. */
    private const array SPECIAL = [
        'servers', 'server_accounts', 'server_group_server', 'applications', 'services', 'settings', 'system_settings',
        'branding_settings', 'automatic_backups',
    ];

    /**
     * Left where the old panel wrote them. The Engine lists only the backups it
     * makes itself, so a 1.x archive cannot become a restorable row of this
     * panel: each is named in the report with the directory it stays in.
     */
    private const array LEFT_IN_PLACE = ['backups'];

    /** Encrypted with the old APP_KEY: decrypted with it and encrypted again with this panel's. */
    private const array REENCRYPTED = [
        'users' => ['two_factor_secret', 'two_factor_recovery_codes'],
        'admins' => ['two_factor_secret', 'two_factor_recovery_codes'],
        'ssl_orders' => ['key'],
    ];

    /** Plain JSON in the old panel, an `encrypted:array` cast here. */
    private const array NOW_ENCRYPTED = [
        'dns_servers' => ['connection_config'],
        'email_servers' => ['connection_config'],
        'remote_backups' => ['connection_config'],
    ];

    /**
     * Old column => this panel's column.
     *
     * @var array<string, array<string, string>>
     */
    private const array RENAMED = [
        'application_access' => ['custom_privileges' => 'privileges'],
    ];

    /**
     * Values for NOT NULL columns the old panel left empty.
     *
     * @var array<string, array<string, string>>
     */
    private const array DEFAULTS = [
        'application_access' => ['privileges' => '[]'],
    ];

    /** Where this panel keeps the old class names on purpose. */
    private const array KEEPS_OLD_CLASS_NAMES = ['sent_update_notifications', 'incident_aggregates', 'notification_templates'];

    /** Settings that describe this install, not the old one. */
    private const array HOST_SETTINGS = ['userapp.url', 'adminapp.url', 'engine-api-token'];

    /**
     * 1.x system settings carried, by the name they get here. The 1.x licence
     * key is not this panel's licence key (2.X is keyless): it is kept as
     * `licensekey_v1`, which the Admin Area hands to the licence server once
     * (`POST /api/v2/claim-v1`, admin-area-controller LicenceClient) to move the
     * 1.x licence to this install's `app_id`, then drops.
     */
    private const array SYSTEM_SETTINGS_KEPT = ['licensekey' => 'licensekey_v1'];

    /** Integrations 1.6 hid on new installs before their release; offered here. */
    private const array SHOWN_INTEGRATIONS = ['dns-manager-for-whmcs'];

    /**
     * Run after the import when this edition has them; each keeps the imported
     * rows and adds what is new. Saving an integration seals its secrets.
     */
    private const array SYNC_COMMANDS = ['integrations:sync', 'notifications:sync', 'admin-groups:sync'];

    private ?Encrypter $oldKey = null;

    private Report $report;

    private bool $write = false;

    /** @var array<int, int> old server id => engine id */
    private array $engines = [];

    /** @var array<int, int> old control-panel server id => its engines row */
    private array $controlPanels = [];

    /** @var array<int, array{type: string, name: string, config: array<string, mixed>}> old control-panel server id => what its row must hold */
    private array $controlPanelRows = [];

    /** @var array<int, string> old server id => its 1.x type */
    private array $serverTypes = [];

    /** @var array<int, array{server_id: int, username: string, service_id: int|null}> */
    private array $accounts = [];

    /** @var array<int, array<string, mixed>> old account id => its 1.x row */
    private array $accountRows = [];

    /** @var array<int, int> old account id => the project it is here */
    private array $projectOfAccount = [];

    /** @var array<int, true> */
    private array $applications = [];

    private ?WpCloudStagings $wpCloudStagings = null;

    /** @var array<int, true> */
    private array $services = [];

    /** @var array<int, array<string, mixed>> imported service id => its prepared row */
    private array $serviceRows = [];

    /** @var array<string, int> "<user id>:<service id>" => the service made for that user's projects on that service */
    private array $ownerServices = [];

    private int $nextServiceId = 1;

    /** @var array<string, array<string, array{nullable: bool}>> */
    private array $columns = [];

    /** @var array<string, list<array<string, mixed>>> rows of the rebuilt tables, ready to insert */
    private array $prepared = [];

    /** @var list<string> the tables this import writes, parents first */
    private array $written = [];

    public function __construct(private readonly EngineSystemInfo $system)
    {
        $this->report = new Report(true);
    }

    /**
     * @param  array<int, int|null>  $engineMap  old server id => engine id, or null for a new Engine row
     */
    public function run(Export $export, array $engineMap, bool $force, bool $dryRun): Report
    {
        $this->report = new Report($dryRun);
        $this->write = ! $dryRun;
        $this->oldKey = self::encrypter($export->appKey());
        $this->refuseUnlessEmpty($force);

        $this->inOneTransaction($dryRun, fn () => $this->import($export, $engineMap));

        if ($this->write) {
            $this->afterWrite($export);
        }

        return $this->report;
    }

    /**
     * Runs the import with foreign keys off, committed unless it is a dry run.
     *
     * @param  callable(): void  $import
     */
    private function inOneTransaction(bool $dryRun, callable $import): void
    {
        Schema::disableForeignKeyConstraints();
        DB::beginTransaction();
        try {
            $import();
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    /**
     * @param  array<int, int|null>  $engineMap
     */
    private function import(Export $export, array $engineMap): void
    {
        $this->importEngines($export, $engineMap);
        $this->readAccounts($export);
        $this->prepareServices($export);
        $this->readWpCloudStagings($export);
        $this->prepareApplications($export);
        $this->prepareControlPanelAccounts($export);
        $this->prepareWpCloudStagings();
        $this->prepareServerGroupEngines($export);
        $this->writeTables($export);
        $this->importSettings($export);
        $this->importSystemSettings($export);
        $this->importBranding($export);
        $this->reportUncopied($export);
        $this->checkForeignKeys();
    }

    private function afterWrite(Export $export): void
    {
        $this->afterImport();
        $this->scheduleBackups($export);
        $this->reportOldBackups($export);
        $this->verify($export);
        $this->verifyControlPanels();
        file_put_contents(storage_path(Report::FILE), json_encode($this->report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function refuseUnlessEmpty(bool $force): void
    {
        foreach (['users', 'admins', 'services'] as $table) {
            if (! $force && Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("this panel already has {$table}; the import expects a new panel (--force replaces what it holds in every table the import writes)");
            }
        }
    }

    /**
     * @param  array<int, int|null>  $map
     */
    private function importEngines(Export $export, array $map): void
    {
        if (! Schema::hasTable('engines')) {
            throw new RuntimeException('this edition has no engines table: import into Pro or Multi');
        }
        $identities = $this->engineIdentities();
        $imported = 0;
        foreach ($export->rows('servers') as $server) {
            $id = self::id($server['id']);
            $type = Payload::string($server['type']);
            $this->serverTypes[$id] = $type;
            if (isset(self::CONTROL_PANEL_TYPES[$type])) {
                $this->importControlPanelServer($server, $map);

                continue;
            }
            if ($type !== 'panelalpha') {
                $this->report->notCarried(sprintf('Server #%d "%s" (%s): this panel manages only PanelAlpha Engines; its accounts, projects and services are not imported', $id, Payload::string($server['name']), $type));

                continue;
            }
            $this->engines[$id] = $this->panelAlphaEngine($server, $map, $identities);
            $imported++;
        }
        $this->report->record('servers', $export->exportedRows('servers'), $imported + count($this->controlPanels), sprintf(
            '%d Engine servers mapped to engines rows, %d control-panel servers as engines rows of their type',
            $imported, count($this->controlPanels),
        ));
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  array<int, int|null>  $map
     */
    private function importControlPanelServer(array $server, array $map): void
    {
        $id = self::id($server['id']);
        if (! self::servesControlPanels()) {
            $this->report->notCarried(sprintf(
                'Server #%d "%s" (%s): refused, only a Multi Server Business panel manages cPanel, DirectAdmin, Plesk and WP Cloud servers; its accounts, projects and services are not imported',
                $id, Payload::string($server['name']), Payload::string($server['type']),
            ));

            return;
        }
        $this->engines[$id] = $this->controlPanelEngine($server, $map);
        $this->controlPanels[$id] = $this->engines[$id];
    }

    /**
     * The Engine an --engine mapping names, else the existing Engine that
     * answers to the server's names, else a new one.
     *
     * @param  array<string, mixed>  $server
     * @param  array<int, int|null>  $map
     * @param  array<int, list<string>>  $identities
     */
    private function panelAlphaEngine(array $server, array $map, array $identities): int
    {
        $id = self::id($server['id']);
        $engineId = array_key_exists($id, $map)
            ? ($map[$id] ?? $this->createEngine($server))
            : ($this->matchEngine($server, $identities) ?? $this->createEngine($server));
        if (! DB::table('engines')->where('id', $engineId)->exists()) {
            throw new RuntimeException("--engine names Engine #{$engineId}, which this panel does not have");
        }

        return $engineId;
    }

    /** edition-multi's table: only a Multi panel serves the control-panel types. */
    private static function servesControlPanels(): bool
    {
        return Schema::hasTable('control_panel_accounts') && Schema::hasColumn('engines', 'type') && Schema::hasColumn('engines', 'connection_config');
    }

    /**
     * A control-panel server as edition-multi stores one: its type, and its
     * connection fields (1.x `connection_config`, with the onboarding domain
     * of `additional_config`) encrypted with this panel's key. An --engine
     * mapping names the row; else the row an earlier import made is reused.
     *
     * @param  array<string, mixed>  $server
     * @param  array<int, int|null>  $map
     */
    private function controlPanelEngine(array $server, array $map): int
    {
        $id = self::id($server['id']);
        $type = Payload::string($server['type']);
        $config = $this->controlPanelConfig($server);
        $row = $this->controlPanelRow($server, $type, $config);
        $this->controlPanelRows[$id] = ['type' => $type, 'name' => Payload::string($row['name']), 'config' => $config];

        $engineId = $this->existingControlPanel($id, $type, $config, $map);
        if ($engineId === null) {
            return DB::table('engines')->insertGetId($row);
        }
        unset($row['created_at']);
        DB::table('engines')->where('id', $engineId)->update($row);

        return $engineId;
    }

    /**
     * @param  array<string, mixed>  $server
     * @return array<string, mixed>
     */
    private function controlPanelConfig(array $server): array
    {
        $config = [];
        foreach (self::decode($server['connection_config']) as $field => $value) {
            $config[$field] = is_string($value) ? $this->oldSecret($value) : $value;
        }
        $onboarding = trim(Payload::string(self::decode($server['additional_config'] ?? null)['onboarding_domain'] ?? null));
        if ($onboarding !== '') {
            $config['onboarding_domain'] = $onboarding;
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function controlPanelRow(array $server, string $type, array $config): array
    {
        $details = array_diff_key(self::decode($server['details'] ?? null), array_flip(self::OLD_HOST_DETAILS));

        return [
            'name' => Payload::string($server['name']),
            'type' => $type,
            'connection_config' => Crypt::encryptString(json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            'is_default' => false,
            'details' => $details === [] ? null : self::encode($details),
            'created_at' => $server['created_at'],
            'updated_at' => $server['updated_at'],
        ] + self::assignedUser($server);
    }

    /**
     * The row an --engine mapping names (it must be of the server's type); an
     * explicit mapping to a new row, null; else the row an earlier import made.
     *
     * @param  array<string, mixed>  $config
     * @param  array<int, int|null>  $map
     */
    private function existingControlPanel(int $id, string $type, array $config, array $map): ?int
    {
        if (($map[$id] ?? null) === null) {
            return array_key_exists($id, $map) ? null : $this->matchControlPanel($type, $config);
        }
        $engineId = (int) $map[$id];
        if (DB::table('engines')->where('id', $engineId)->value('type') !== $type) {
            throw new RuntimeException("--engine names Engine #{$engineId} for old server #{$id}, which is not a {$type} server of this panel");
        }

        return $engineId;
    }

    /**
     * The owner of an Engine row, where this edition's engines have one.
     *
     * @param  array<string, mixed>  $server
     * @return array{assigned_user_id?: int|null}
     */
    private static function assignedUser(array $server): array
    {
        return Schema::hasColumn('engines', 'assigned_user_id')
            ? ['assigned_user_id' => Payload::int($server['assigned_user_id'] ?? null)]
            : [];
    }

    /**
     * The row of this type that names the same panel (address and user, or
     * WP Cloud's client), as a second import with --force finds its own.
     *
     * @param  array<string, mixed>  $config
     */
    private function matchControlPanel(string $type, array $config): ?int
    {
        $wanted = self::controlPanelIdentity($config);
        foreach (DB::table('engines')->where('type', $type)->orderBy('id')->get(['id', 'connection_config']) as $engine) {
            try {
                $stored = Payload::object(json_decode(Crypt::decryptString(Payload::string($engine->connection_config)), true));
            } catch (Throwable) {
                continue;
            }
            if (self::controlPanelIdentity($stored) === $wanted) {
                return self::id($engine->id);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function controlPanelIdentity(array $config): string
    {
        $url = strtolower(trim(Payload::string($config['url'] ?? null)));

        return implode('|', [self::host($url) ?: $url, strtolower(Payload::string($config['username'] ?? null)), Payload::string($config['client_identifier'] ?? null)]);
    }

    /**
     * 1.x keeps connection fields as they were typed; one sealed with the old
     * key is opened, so either form arrives readable.
     */
    private function oldSecret(string $value): string
    {
        try {
            return $this->oldKey()->decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }

    /**
     * Every name and address each existing Engine answers to: its API host,
     * the strings in its stored details, and for the default Engine its own
     * system info.
     *
     * @return array<int, list<string>>
     */
    private function engineIdentities(): array
    {
        $identities = [];
        $engines = DB::table('engines')->orderBy('id');
        if (Schema::hasColumn('engines', 'type')) {
            $engines->where('type', 'panelalpha');
        }
        foreach ($engines->get() as $engine) {
            $names = [self::host(Payload::string($engine->api_url))];
            $names = [...$names, ...self::strings(self::decode($engine->details))];
            if (in_array($engine->is_default, [true, 1, '1'], true)) {
                try {
                    $this->system->refresh();
                } catch (Throwable) {
                }
                $names = [...$names, ...self::strings($this->system->get())];
            }
            $identities[self::id($engine->id)] = array_values(array_unique(array_filter(array_map('strtolower', $names))));
        }

        return $identities;
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  array<int, list<string>>  $identities
     */
    private function matchEngine(array $server, array $identities): ?int
    {
        $config = self::decode($server['connection_config']);
        $details = self::decode($server['details']);
        $wanted = array_filter(array_map('strtolower', [
            self::host(Payload::string($config['api_url'] ?? '')),
            Payload::string($details['hostname'] ?? ''),
            ...self::strings(Payload::object($details['ip_addresses'] ?? null)),
        ]));
        foreach ($identities as $engineId => $names) {
            if (array_intersect($wanted, $names) !== []) {
                return $engineId;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private function createEngine(array $server): int
    {
        $config = self::decode($server['connection_config']);
        if (! Schema::hasTable('server_group_engine')) {
            throw new RuntimeException(sprintf(
                'old server #%d (%s) is not this panel\'s Engine, and only Multi adds Engines; if it is the same server, pass --engine=%d=<engine id>',
                self::id($server['id']), Payload::string($config['api_url'] ?? '?'), self::id($server['id']),
            ));
        }
        $row = [
            'name' => Payload::string($server['name']),
            'api_url' => Payload::string($config['api_url'] ?? ''),
            'api_token' => Crypt::encryptString(Payload::string($config['api_token'] ?? '')),
            'is_default' => false,
            'details' => self::encode($server['details']),
            'created_at' => $server['created_at'],
            'updated_at' => $server['updated_at'],
        ] + self::assignedUser($server);
        $this->report->notCarried(sprintf('Server #%d "%s" added as a new Engine (%s); check its connection in Servers', self::id($server['id']), $row['name'], $row['api_url']));

        return DB::table('engines')->insertGetId($row);
    }

    private function readAccounts(Export $export): void
    {
        foreach ($export->rows('server_accounts') as $account) {
            if ($account['deleted_at'] !== null) {
                continue;
            }
            $this->accounts[self::id($account['id'])] = [
                'server_id' => self::id($account['server_id']),
                'username' => Payload::string($account['username']),
                'service_id' => $account['service_id'] === null ? null : self::id($account['service_id']),
            ];
            $this->accountRows[self::id($account['id'])] = $account;
        }
        $this->report->record('server_accounts', $export->exportedRows('server_accounts'), 0, 'not a table here: an account is its Engine project; on a control-panel server also a control_panel_accounts row');
    }

    private function prepareServices(Export $export): void
    {
        $plans = [];
        foreach ($export->rows('plans') as $plan) {
            $plans[self::id($plan['id'])] = $plan;
        }
        $default = Payload::int(DB::table('engines')->where('is_default', true)->value('id'));
        $this->prepared['services'] = [];
        $imported = 0;
        $groups = [];
        foreach ($export->rows('server_group_server') as $link) {
            $groups[self::id($link['server_group_id'])][] = self::id($link['server_id']);
        }
        foreach ($export->rows('services') as $service) {
            $engineId = $this->engineOfService($service, $plans[self::id($service['plan_id'])] ?? null, $default, $groups);
            if ($engineId === null) {
                $this->report->notCarried(sprintf('Service #%d (user #%d, plan #%d): its accounts are on a server this panel cannot manage', self::id($service['id']), self::id($service['user_id']), self::id($service['plan_id'])));

                continue;
            }
            $row = ['engine_id' => $engineId] + $service;
            $this->prepared['services'][] = $row;
            $this->services[self::id($service['id'])] = true;
            $this->serviceRows[self::id($service['id'])] = $row;
            $imported++;
        }
        foreach ($export->rows('services') as $service) {
            $this->nextServiceId = max($this->nextServiceId, self::id($service['id']) + 1);
        }
        $this->report->record('services', $export->exportedRows('services'), $imported);
    }

    /**
     * The server of the service's account; without one, the server 1.x
     * recorded for the service (`config.server_id`) or its plan's. A
     * control-panel plan placed by server group takes the group's first
     * server of its type.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, mixed>|null  $plan
     * @param  array<int, list<int>>  $groups  server group id => old server ids
     */
    private function engineOfService(array $service, ?array $plan, ?int $default, array $groups): ?int
    {
        $serviceId = self::id($service['id']);
        foreach ($this->accounts as $account) {
            if ($account['service_id'] === $serviceId) {
                return $this->engines[$account['server_id']] ?? null;
            }
        }
        if ($plan === null) {
            return null;
        }
        $type = Payload::string($plan['server_type']);
        $server = Payload::int(self::decode($service['config'] ?? null)['server_id'] ?? null);
        if ($server !== null && ($this->serverTypes[$server] ?? null) === $type && isset($this->engines[$server])) {
            return $this->engines[$server];
        }
        if ($type === 'panelalpha') {
            return $this->engines[self::id($plan['server_id'])] ?? $default;
        }
        if (! isset(self::CONTROL_PANEL_TYPES[$type])) {
            return null;
        }
        if (isset($this->engines[self::id($plan['server_id'])])) {
            return $this->engines[self::id($plan['server_id'])];
        }
        foreach ($groups[self::id($plan['server_group_id'] ?? null)] ?? [] as $server) {
            if (($this->serverTypes[$server] ?? null) === $type && isset($this->engines[$server])) {
                return $this->engines[$server];
            }
        }

        return null;
    }

    private function prepareApplications(Export $export): void
    {
        $this->prepared['applications'] = [];
        $seen = [];
        $imported = 0;
        foreach ($export->rows('applications') as $app) {
            if ($app['deleted_at'] !== null) {
                continue;
            }
            $reason = $this->applicationNotCarried($app, $seen);
            if ($reason !== null) {
                $this->report->notCarried(sprintf('Project #%d "%s" (%s): %s', self::id($app['id']), Payload::string($app['name']), Payload::string($app['domain']), $reason));

                continue;
            }
            $account = $this->accounts[self::id($app['server_account_id'])];
            $engineId = $this->engines[$account['server_id']];
            $seen[$engineId][$account['username']] = self::id($app['id']);
            $this->prepareApplication($app, $account, $engineId);
            $imported++;
        }
        $accountsOnly = $this->prepareAccountProjects($export, $seen);
        $this->report->record('applications', $export->exportedRows('applications'), $imported + $accountsOnly, sprintf(
            'Engine and control-panel projects, keyed by the old account username%s',
            $accountsOnly > 0 ? sprintf('; %d added: a control-panel hosting account without a site is the project of its service', $accountsOnly) : '',
        ));
        $this->reportOwnerServices();
    }

    /**
     * @param  array<string, mixed>  $app
     * @param  array{server_id: int, username: string, service_id: int|null}  $account
     */
    private function prepareApplication(array $app, array $account, int $engineId): void
    {
        $this->projectOfAccount[self::id($app['server_account_id'])] = self::id($app['id']);
        $serviceId = $this->importedService($account);
        if ($serviceId !== null && ($app['user_id'] ?? null) !== null) {
            $serviceId = $this->serviceOwnedBy(self::id($app['user_id']), $serviceId);
        }
        $this->prepared['applications'][] = [
            'id' => $app['id'],
            'engine_id' => $engineId,
            'engine_username' => $account['username'],
            'name' => $app['name'],
            'domain' => $app['domain'],
            'status' => $app['status'],
            'type' => $app['type'] ?? 'wordpress',
            'service_id' => $serviceId,
            'staging_of_id' => $this->wpCloudStagings?->liveOf(self::id($app['id'])),
            'panel_created_at' => $app['created_at'],
            'created_at' => $app['created_at'],
            'updated_at' => $app['updated_at'],
        ];
        $this->applications[self::id($app['id'])] = true;
    }

    /**
     * The account's service, when it was imported.
     *
     * @param  array{server_id: int, username: string, service_id: int|null}  $account
     */
    private function importedService(array $account): ?int
    {
        return $account['service_id'] !== null && isset($this->services[$account['service_id']]) ? $account['service_id'] : null;
    }

    private function reportOwnerServices(): void
    {
        if ($this->ownerServices === []) {
            return;
        }
        $services = $this->report->tables()['services'] ?? ['exported' => 0, 'imported' => 0];
        $this->report->record('services', $services['exported'], $services['imported'] + count($this->ownerServices), sprintf(
            '%d added: a site the 1.x panel gave to another user than its service\'s owner (the single-server panel puts every site on one service) gets a service of that user, on the same plan',
            count($this->ownerServices),
        ));
    }

    /**
     * Here a project belongs to its service's owner; in 1.x a site had its own owner (`applications.user_id`), and
     * the single-server panel put every site on the one default service. A site whose owner is not its service's
     * owner moves to a service of that owner: a copy of the old service (plan, Engine, status) with a new id, one
     * per owner and old service.
     */
    private function serviceOwnedBy(int $owner, int $serviceId): int
    {
        $row = $this->serviceRows[$serviceId];
        if (self::id($row['user_id']) === $owner) {
            return $serviceId;
        }
        $key = $owner.':'.$serviceId;
        if (! isset($this->ownerServices[$key])) {
            $id = $this->nextServiceId++;
            $this->ownerServices[$key] = $id;
            $copy = ['id' => $id, 'user_id' => $owner] + $row;
            $this->prepared['services'][] = $copy;
            $this->services[$id] = true;
            $this->serviceRows[$id] = $copy;
        }

        return $this->ownerServices[$key];
    }

    /**
     * Here a control-panel hosting account is a project. One the 1.x panel
     * kept without a site (a plan sharing one account before its first site)
     * becomes the project of its service, named after its domain; otherwise
     * the first sync would mirror it without a service.
     *
     * @param  array<int, array<string, int>>  $seen
     */
    private function prepareAccountProjects(Export $export, array $seen): int
    {
        $nextId = 1;
        foreach ($export->rows('applications') as $app) {
            $nextId = max($nextId, self::id($app['id']) + 1);
        }
        $added = 0;
        foreach ($this->accounts as $accountId => $account) {
            $engineId = $this->controlPanels[$account['server_id']] ?? null;
            if ($engineId === null || $account['username'] === '' || isset($seen[$engineId][$account['username']])) {
                continue;
            }
            $row = $this->accountRows[$accountId];
            $id = $nextId++;
            $seen[$engineId][$account['username']] = $id;
            $this->projectOfAccount[$accountId] = $id;
            $this->prepared['applications'][] = [
                'id' => $id,
                'engine_id' => $engineId,
                'engine_username' => $account['username'],
                'name' => Payload::string($row['domain'] ?? null) ?: $account['username'],
                'domain' => $row['domain'] ?? null,
                'status' => ($row['status'] ?? null) === 'suspended' ? 'suspended' : 'active',
                'type' => Application::TYPE_CUSTOM,
                'service_id' => $this->importedService($account),
                'panel_created_at' => $row['created_at'] ?? null,
                'created_at' => $row['created_at'] ?? null,
                'updated_at' => $row['updated_at'] ?? null,
            ];
            $this->applications[$id] = true;
            $added++;
        }

        return $added;
    }

    /**
     * The hosting accounts of the control-panel servers (1.x `server_accounts`)
     * as edition-multi keeps them, with their ids: the account a project
     * names, and what the panel keeps of it (a WP Cloud site's `remote_id`).
     * One never created on the server (no username) is not an account there.
     */
    private function prepareControlPanelAccounts(Export $export): void
    {
        if ($this->controlPanels === []) {
            return;
        }
        $emails = [];
        foreach ($export->rows('users') as $user) {
            $emails[self::id($user['id'])] = Payload::nullableString($user['email'] ?? null);
        }
        $this->prepared['control_panel_accounts'] = [];
        $exported = 0;
        $taken = [];
        foreach ($this->accountRows as $accountId => $row) {
            $account = $this->accounts[$accountId];
            $engineId = $this->controlPanels[$account['server_id']] ?? null;
            if ($engineId === null) {
                continue;
            }
            $exported++;
            if ($account['username'] === '' || isset($taken[$engineId][$account['username']])) {
                continue;
            }
            $taken[$engineId][$account['username']] = true;
            $this->prepared['control_panel_accounts'][] = [
                'id' => $accountId,
                'engine_id' => $engineId,
                'username' => $account['username'],
                'domain' => Payload::string($row['domain'] ?? null),
                'email' => $emails[self::id($row['user_id'] ?? null)] ?? null,
                'name' => $account['username'],
                'details' => self::decode($row['details'] ?? null) === [] ? null : self::encode($row['details']),
                'created_at' => $row['created_at'] ?? null,
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }
        $this->report->record('control_panel_accounts', $exported, count($this->prepared['control_panel_accounts']), 'from server_accounts of the cPanel, DirectAdmin, Plesk and WP Cloud servers');
    }

    /** The WP Cloud stagings, which this panel keeps only on Multi Server Business. */
    private function readWpCloudStagings(Export $export): void
    {
        $this->wpCloudStagings = self::servesControlPanels() && WpCloudStagings::served() ? WpCloudStagings::of($export) : null;
    }

    /** Each WP Cloud staging is the staging of its live project, as the server lists it. */
    private function prepareWpCloudStagings(): void
    {
        if ($this->wpCloudStagings === null) {
            return;
        }
        $accounts = [];
        foreach ($this->prepared['control_panel_accounts'] ?? [] as $account) {
            $accounts[self::id($account['id'])] = ['engine_id' => self::id($account['engine_id']), 'username' => Payload::string($account['username'])];
        }
        $this->prepared['control_panel_stagings'] = $this->wpCloudStagings->rows($accounts);
        if ($this->prepared['control_panel_stagings'] !== []) {
            $this->report->record('control_panel_stagings', 0, count($this->prepared['control_panel_stagings']), 'the WP Cloud staging sites, each the staging of its live project');
        }
    }

    /**
     * @param  array<string, mixed>  $app
     * @param  array<int, array<string, int>>  $seen
     */
    private function applicationNotCarried(array $app, array $seen): ?string
    {
        $account = $this->accounts[self::id($app['server_account_id'])] ?? null;
        if ($account === null) {
            return 'its hosting account is gone';
        }
        $engineId = $this->engines[$account['server_id']] ?? null;
        if ($engineId === null) {
            return 'it is on a server this panel cannot manage';
        }
        if ($account['username'] === '') {
            // A 1.x account that was never created on the server (pending) has no username: there is no Engine
            // project to point at, and an empty one would address the Engine's list of all projects.
            return 'its hosting account was never created on the server (no username)';
        }
        if ($app['staging'] !== null && $this->wpCloudStagings?->liveOf(self::id($app['id'])) === null) {
            return sprintf('a staging copy inside the account of project #%d; the site stays on the Engine as a domain of %s', self::id($app['staging']), $account['username']);
        }
        if (isset($seen[$engineId][$account['username']])) {
            return sprintf('a second site in account %s, which is already project #%d', $account['username'], $seen[$engineId][$account['username']]);
        }

        return null;
    }

    private function prepareServerGroupEngines(Export $export): void
    {
        if (! Schema::hasTable('server_group_engine')) {
            return;
        }
        $this->prepared['server_group_engine'] = [];
        $imported = 0;
        foreach ($export->rows('server_group_server') as $link) {
            $engineId = $this->engines[self::id($link['server_id'])] ?? null;
            if ($engineId === null) {
                continue;
            }
            $this->prepared['server_group_engine'][] = ['engine_id' => $engineId] + $link;
            $imported++;
        }
        $this->report->record('server_group_server', $export->exportedRows('server_group_server'), $imported, 'as server_group_engine');
    }

    private function importSettings(Export $export): void
    {
        $imported = 0;
        foreach ($export->rows('settings') as $setting) {
            if (in_array($setting['name'], self::HOST_SETTINGS, true)) {
                continue;
            }
            $values = $this->row('settings', $setting);
            unset($values['id']);
            DB::table('settings')->updateOrInsert(['name' => $setting['name']], $values);
            $imported++;
        }
        $this->report->record('settings', $export->exportedRows('settings'), $imported, 'kept this install\'s '.implode(', ', self::HOST_SETTINGS));
    }

    private function importSystemSettings(Export $export): void
    {
        if (! Schema::hasTable('system_settings')) {
            return;
        }
        $imported = 0;
        foreach ($export->rows('system_settings') as $setting) {
            $name = self::SYSTEM_SETTINGS_KEPT[Payload::string($setting['name'] ?? null)] ?? null;
            if ($name === null || Payload::string($setting['value'] ?? null) === '') {
                continue;
            }
            $values = $this->row('system_settings', $setting);
            unset($values['id']);
            $values['name'] = $name;
            DB::table('system_settings')->updateOrInsert(['name' => $name], $values);
            $imported++;
        }
        $kept = array_map(static fn (string $from, string $to): string => "{$from} (as {$to})", array_keys(self::SYSTEM_SETTINGS_KEPT), self::SYSTEM_SETTINGS_KEPT);
        $this->report->record('system_settings', $export->exportedRows('system_settings'), $imported, 'only '.implode(', ', $kept));
    }

    /**
     * The old `branding_settings` rows are this panel's `<name>.branding` settings (`userapp.branding`).
     */
    private function importBranding(Export $export): void
    {
        $imported = 0;
        foreach ($export->rows('branding_settings') as $branding) {
            DB::table('settings')->updateOrInsert(
                ['name' => Payload::string($branding['name']).'.branding'],
                $this->row('settings', ['value' => $branding['value'], 'created_at' => $branding['created_at'], 'updated_at' => $branding['updated_at']]),
            );
            $imported++;
        }
        $this->report->record('branding_settings', $export->exportedRows('branding_settings'), $imported, 'as the <name>.branding settings');
    }

    /**
     * The old panel ran automatic backups itself; here each is the Engine's
     * schedule of the project, set through the panel's own backup service. A
     * project whose server refuses keeps no schedule and is reported.
     */
    private function scheduleBackups(Export $export): void
    {
        $scheduled = 0;
        foreach ($export->rows('automatic_backups') as $backup) {
            $applicationId = self::id($backup['application_id']);
            if (! isset($this->applications[$applicationId])) {
                continue;
            }
            // 1.x stored every frequency but `never` as its cron; `never` (automatic backups off) has none.
            $cron = Payload::string($backup['cron_frequency'] ?? '');
            $off = ($backup['frequency'] ?? null) === 'never' || trim($cron) === '';
            try {
                $application = Application::query()->findOrFail($applicationId);
                app(BackupService::class)->updateAutomaticBackup($application, $off ? ['frequency' => 'never'] : ['frequency' => 'custom', 'cron_frequency' => $cron]);
                $scheduled++;
            } catch (Throwable $e) {
                $this->report->notCarried(sprintf('Automatic backups of project #%d (%s): its server refused the schedule: %s', $applicationId, Payload::string($backup['cron_frequency']), $e->getMessage()));
            }
        }
        $this->report->record('automatic_backups', $export->exportedRows('automatic_backups'), $scheduled, 'as the projects\' Engine backup schedules');
    }

    /**
     * The old panel's backups: its own archives in each account's `backups`
     * directory, which the Engine cannot list (it knows only what it wrote).
     * Every one is named in the report so the operator can still find and
     * restore it by hand; none is registered here.
     */
    private function reportOldBackups(Export $export): void
    {
        $named = [];
        foreach ($this->prepared['applications'] as $application) {
            $named[self::id($application['id'])] = sprintf('#%d "%s" (%s)', self::id($application['id']), Payload::string($application['name']), Payload::string($application['domain']));
        }

        foreach ($export->rows('backups') as $backup) {
            $applicationId = self::id($backup['application_id']);
            if (! isset($named[$applicationId])) {
                continue;
            }
            $kind = trim(Payload::string($backup['type'] ?? null).' '.Payload::string($backup['mode'] ?? null));
            $note = trim(Payload::string($backup['note'] ?? null));
            $this->report->notCarried(sprintf(
                'Backup #%d%s of project %s (%s%s): the archive stays in the account\'s home in its backups directory; the Engine lists only the backups it makes, so restore it from there',
                self::id($backup['id']),
                $kind === '' ? '' : ' ('.$kind.')',
                $named[$applicationId],
                Payload::string($backup['created_at'] ?? null),
                $note === '' ? '' : ', '.$note,
            ));
        }

        $exported = $export->exportedRows('backups');
        $this->report->record('backups', $exported, 0, $exported === 0
            ? 'none in the old panel'
            : 'left in each account\'s home, in its backups directory: the Engine lists only the backups it makes');
    }

    /**
     * Empties every table the import writes, children first, then fills them
     * parents first, in the order their foreign keys give: correct whether or
     * not the connection enforces foreign keys.
     */
    private function writeTables(Export $export): void
    {
        $tables = self::inDependencyOrder([...$this->copiedTables($export), ...array_keys($this->prepared)]);
        $this->written = $tables;
        $cleared = Schema::hasTable('engine_sync_states') ? [...$tables, 'engine_sync_states'] : $tables;
        foreach (array_reverse(self::inDependencyOrder($cleared)) as $table) {
            DB::table($table)->delete();
        }
        foreach ($tables as $table) {
            if (! isset($this->prepared[$table])) {
                $this->copyTable($export, $table);

                continue;
            }
            foreach ($this->prepared[$table] as $row) {
                $this->insert($table, $row);
            }
        }
    }

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    private static function inDependencyOrder(array $tables): array
    {
        $parents = [];
        foreach ($tables as $table) {
            $parents[$table] = array_values(array_intersect(array_map(
                static fn (array $key): string => Payload::string($key['foreign_table']),
                Schema::getForeignKeys($table),
            ), $tables));
        }
        $ordered = [];
        $visit = static function (string $table, array $path) use (&$visit, &$ordered, $parents): void {
            if (in_array($table, $ordered, true) || in_array($table, $path, true)) {
                return;
            }
            foreach ($parents[$table] as $parent) {
                $visit($parent, [...$path, $table]);
            }
            $ordered[] = $table;
        };
        foreach ($tables as $table) {
            $visit($table, []);
        }

        return $ordered;
    }

    /**
     * @return list<string>
     */
    private function copiedTables(Export $export): array
    {
        return array_values(array_filter(
            $export->tables(),
            fn (string $table): bool => ! isset(self::SKIPPED[$table]) && ! in_array($table, self::SPECIAL, true)
                && ! in_array($table, self::LEFT_IN_PLACE, true) && Schema::hasTable($table),
        ));
    }

    private function copyTable(Export $export, string $table): void
    {
        $parents = $this->parentKeys($table);
        $imported = 0;
        $dropped = 0;
        /** @var array<string, array{dropped: int, cleared: int}> $orphans parent table => rows that pointed at a missing row of it */
        $orphans = [];
        foreach ($export->rows($table) as $row) {
            $row = $this->relink($table, $row);
            if ($row === null) {
                $dropped++;

                continue;
            }
            $row = $this->unlinkMissingParents($table, $row, $parents, $orphans);
            if ($row === null) {
                continue;
            }
            $this->insert($table, $row);
            $imported++;
        }
        $notes = $dropped > 0 ? ["{$dropped} rows of projects or services not imported"] : [];
        foreach ($orphans as $parent => $count) {
            if ($count['dropped'] > 0) {
                $notes[] = "{$count['dropped']} rows of {$parent} rows that do not exist not imported";
            }
            if ($count['cleared'] > 0) {
                $notes[] = "{$count['cleared']} links to {$parent} rows that do not exist cleared";
            }
        }
        $this->report->record($table, $export->exportedRows($table), $imported, implode('; ', $notes));
    }

    /**
     * The foreign keys of `$table` whose parent rows are all in place before
     * its rows are copied: a parent this import writes earlier (dependency
     * order), or one it does not write at all. A key to the table itself or to
     * a table of a cycle written later is left to the final foreign key check.
     *
     * @return list<array{column: string, parent: string, ids: array<string, true>}>
     */
    private function parentKeys(string $table): array
    {
        $position = array_search($table, $this->written, true);
        $keys = [];
        foreach (Payload::objects(Schema::getForeignKeys($table)) as $key) {
            $columns = Payload::strings($key['columns'] ?? []);
            $parentColumns = Payload::strings($key['foreign_columns'] ?? []);
            $parent = Payload::string($key['foreign_table'] ?? '');
            if (count($columns) !== 1 || count($parentColumns) !== 1 || $parent === $table) {
                continue;
            }
            $parentPosition = array_search($parent, $this->written, true);
            if ($parentPosition !== false && ($position === false || $parentPosition > $position)) {
                continue;
            }
            $ids = array_map(static fn (mixed $id): string => Payload::string($id), DB::table($parent)->pluck($parentColumns[0])->all());
            $keys[] = ['column' => $columns[0], 'parent' => $parent, 'ids' => array_fill_keys($ids, true)];
        }

        return $keys;
    }

    /**
     * 1.x declared few foreign keys, so a row can point at a row deleted long
     * ago (an SSL order's logs outlive the order), and a row can point at one
     * this import left out (the SSL order of a project not imported). Such a
     * link is cleared where the column allows it; the row is dropped where it
     * does not, as this panel would have deleted it with its parent.
     *
     * @param  array<string, mixed>  $row
     * @param  list<array{column: string, parent: string, ids: array<string, true>}>  $parents
     * @param  array<string, array{dropped: int, cleared: int}>  $orphans
     * @return array<string, mixed>|null
     */
    private function unlinkMissingParents(string $table, array $row, array $parents, array &$orphans): ?array
    {
        foreach ($parents as $key) {
            $value = Payload::string($row[$key['column']] ?? null);
            if ($value === '' || isset($key['ids'][$value])) {
                continue;
            }
            $orphans[$key['parent']] ??= ['dropped' => 0, 'cleared' => 0];
            if (! ($this->columns($table)[$key['column']]['nullable'] ?? false)) {
                $orphans[$key['parent']]['dropped']++;

                return null;
            }
            $orphans[$key['parent']]['cleared']++;
            $row[$key['column']] = null;
        }

        return $row;
    }

    /**
     * A row pointing at a project or service that was not imported keeps its
     * place with the link cleared where the column allows it, and is dropped
     * where it does not. A plan's server becomes its Engine.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function relink(string $table, array $row): ?array
    {
        foreach (['application_id' => $this->applications, 'service_id' => $this->services] as $column => $kept) {
            if (! isset($row[$column]) || isset($kept[self::id($row[$column])]) || ! $this->hasColumn($table, $column)) {
                continue;
            }
            if (! $this->columns($table)[$column]['nullable']) {
                return null;
            }
            $row[$column] = null;
        }
        if ($table === 'plans' && isset($row['server_id'])) {
            $row['server_id'] = $this->engines[self::id($row['server_id'])] ?? null;
        }
        // Here `server_account_id` (SSL orders, DNS zones, e-mail domains, diagnostics) names the project.
        if (isset($row['server_account_id']) && $this->hasColumn($table, 'server_account_id')) {
            $project = $this->projectOfAccount[self::id($row['server_account_id'])] ?? null;
            if ($project === null && ! $this->columns($table)['server_account_id']['nullable']) {
                return null;
            }
            $row['server_account_id'] = $project;
        }

        return $row;
    }

    private function reportUncopied(Export $export): void
    {
        foreach ($export->tables() as $table) {
            if (isset(self::SKIPPED[$table])) {
                $this->report->record($table, $export->exportedRows($table), 0, 'skipped: '.self::SKIPPED[$table]);
            } elseif (in_array($table, self::LEFT_IN_PLACE, true)) {
                continue;
            } elseif (! Schema::hasTable($table) && ! in_array($table, self::SPECIAL, true)) {
                $this->report->record($table, $export->exportedRows($table), 0, 'no such table in this panel');
            }
        }
    }

    /**
     * Reads every copied row back and compares it with the export, column by
     * column (secrets decrypted with each key). A difference is reported per
     * table; the import itself stays.
     */
    private function verify(Export $export): void
    {
        foreach ([...$this->copiedTables($export), 'services'] as $table) {
            if (! $this->hasColumn($table, 'id')) {
                continue;
            }
            $differences = 0;
            $checked = 0;
            $columns = [];
            $parents = $table === 'services' ? [] : $this->parentKeys($table);
            $orphans = [];
            foreach ($export->rows($table) as $row) {
                $row = $table === 'services' ? $row : $this->relink($table, $row);
                $row = $row === null ? null : $this->unlinkMissingParents($table, $row, $parents, $orphans);
                $stored = $row === null ? null : DB::table($table)->where('id', $row['id'])->first();
                if ($row === null || $stored === null) {
                    continue;
                }
                $checked++;
                $differing = $this->differingColumns($table, $row, (array) $stored);
                $differences += $differing === [] ? 0 : 1;
                $columns = array_unique([...$columns, ...$differing]);
            }
            $entry = $this->report->tables()[$table] ?? null;
            if ($entry !== null) {
                $result = $differences > 0
                    ? sprintf('%d of %d rows read back different (%s)', $differences, $checked, implode(', ', $columns))
                    : "{$checked} rows read back identical";
                $this->report->record($table, $entry['exported'], $entry['imported'], trim($entry['note'].'; '.$result, '; '));
            }
        }
    }

    /**
     * Reads every control-panel server and account back: the server's type,
     * name and connection (decrypted with this panel's key), the account's
     * server, name, domain and details, and that its project names it.
     */
    private function verifyControlPanels(): void
    {
        if ($this->controlPanels === []) {
            return;
        }
        $this->verifyControlPanelServers();
        $this->verifyControlPanelAccounts();
    }

    private function verifyControlPanelServers(): void
    {
        $differing = [];
        foreach ($this->controlPanelRows as $oldId => $expected) {
            if (! $this->controlPanelServerReadsBack($this->controlPanels[$oldId], $expected)) {
                $differing[] = "#{$oldId}";
            }
        }
        $servers = $this->report->tables()['servers'];
        $this->report->record('servers', $servers['exported'], $servers['imported'], $servers['note'].'; '.($differing === []
            ? sprintf('%d control-panel servers read back identical', count($this->controlPanelRows))
            : sprintf('%d of %d control-panel servers read back different (%s)', count($differing), count($this->controlPanelRows), implode(', ', $differing))));
    }

    /**
     * @param  array{type: string, name: string, config: array<string, mixed>}  $expected
     */
    private function controlPanelServerReadsBack(int $engineId, array $expected): bool
    {
        $stored = DB::table('engines')->where('id', $engineId)->first();
        try {
            $config = $stored === null ? null : json_decode(Crypt::decryptString(Payload::string($stored->connection_config)), true);
        } catch (DecryptException) {
            $config = null;
        }

        return ! ($stored === null || $stored->type !== $expected['type'] || $stored->name !== $expected['name'] || $config != $expected['config']);
    }

    private function verifyControlPanelAccounts(): void
    {
        $differing = [];
        foreach ($this->prepared['control_panel_accounts'] ?? [] as $account) {
            if (! $this->controlPanelAccountReadsBack($account)) {
                $differing[] = '#'.Payload::string($account['id']);
            }
        }
        $accounts = $this->report->tables()['control_panel_accounts'];
        $checked = count($this->prepared['control_panel_accounts'] ?? []);
        $this->report->record('control_panel_accounts', $accounts['exported'], $accounts['imported'], $accounts['note'].'; '.($differing === []
            ? "{$checked} rows read back identical, each with its project"
            : sprintf('%d of %d rows read back different or without their project (%s)', count($differing), $checked, implode(', ', $differing))));
    }

    /**
     * @param  array<string, mixed>  $account
     */
    private function controlPanelAccountReadsBack(array $account): bool
    {
        $stored = DB::table('control_panel_accounts')->where('id', $account['id'])->first();
        $project = DB::table('applications')->where('engine_id', $account['engine_id'])->where('engine_username', $account['username'])->exists();

        return $stored !== null && $project
            && self::id($stored->engine_id) === $account['engine_id']
            && $stored->username === $account['username']
            && $stored->domain === $account['domain']
            && json_decode(Payload::string($stored->details), true) == json_decode(Payload::string($account['details']), true);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<array-key, mixed>  $stored
     * @return list<string>
     */
    private function differingColumns(string $table, array $old, array $stored): array
    {
        $expected = $this->row($table, $old);

        return array_values(array_filter(
            array_keys($expected),
            fn (string $column): bool => array_key_exists($column, $stored) && ! $this->sameValue($table, $column, $expected[$column], $stored[$column]),
        ));
    }

    private function sameValue(string $table, string $column, mixed $expected, mixed $stored): bool
    {
        if (in_array($column, self::REENCRYPTED[$table] ?? [], true) || in_array($column, self::NOW_ENCRYPTED[$table] ?? [], true)) {
            return $expected === null ? $stored === null : Crypt::decrypt(Payload::string($expected), false) === Crypt::decrypt(Payload::string($stored), false);
        }
        if (is_string($expected) && is_string($stored) && is_array(json_decode($expected, true))) {
            return json_decode($expected, true) == json_decode($stored, true);
        }

        return Payload::string($expected) === Payload::string($stored);
    }

    private function checkForeignKeys(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }
        $violations = DB::select('PRAGMA foreign_key_check');
        if ($violations === []) {
            return;
        }
        $first = array_map(static function (mixed $violation): string {
            $v = Payload::object(json_decode((string) json_encode($violation), true));

            return sprintf('%s row %s -> %s', Payload::string($v['table'] ?? ''), Payload::string($v['rowid'] ?? ''), Payload::string($v['parent'] ?? ''));
        }, array_slice($violations, 0, 5));
        throw new RuntimeException(sprintf('%d rows point at rows that do not exist (%s); nothing was imported', count($violations), implode('; ', $first)));
    }

    /**
     * A panel that arrives with its projects is set up, so the Admin Area's
     * first-run banner (`flag.configuration_missing`) stays off. '' is what the
     * wizard's last step stores; 'false' would keep the banner.
     */
    private function markSetupDone(): void
    {
        if ($this->applications === [] || ! Schema::hasTable('settings')) {
            return;
        }

        Setting::set('flag.configuration_missing', '');
    }

    private function afterImport(): void
    {
        $this->markSetupDone();
        $commands = array_keys(Artisan::all());
        foreach (self::SYNC_COMMANDS as $command) {
            if (in_array($command, $commands, true)) {
                Artisan::call($command);
            }
        }
        $resellers = self::resellersWithSmtpPassword();
        if ($resellers > 0) {
            $this->report->notCarried($resellers === 1
                ? '1 reseller\'s SMTP password is stored as the old panel kept it, unsealed, until the reseller saves the e-mail settings again'
                : sprintf('%d resellers\' SMTP passwords are stored as the old panel kept them, unsealed, until each reseller saves the e-mail settings again', $resellers));
        }
    }

    /**
     * The old panel's reseller SMTP password lives in the user's `config` (`reseller_settings.email.smtp_password`), and
     * every user has the key with a null value: only a filled one is a password this import carries unsealed.
     */
    private static function resellersWithSmtpPassword(): int
    {
        // The old panel's `config` column exists on a paid panel only; Community has no reseller to warn about.
        if (! Schema::hasColumn('users', 'config')) {
            return 0;
        }

        $resellers = 0;
        foreach (DB::table('users')->pluck('config') as $config) {
            $settings = Payload::object(Payload::object(json_decode(Payload::string($config), true))['reseller_settings'] ?? null);
            $email = Payload::object($settings['email'] ?? null);
            if (trim(Payload::string($email['smtp_password'] ?? null)) !== '') {
                $resellers++;
            }
        }

        return $resellers;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function insert(string $table, array $row): void
    {
        try {
            DB::table($table)->insert($this->row($table, $row));
        } catch (QueryException $e) {
            $reason = $e->getPrevious()?->getMessage() ?? $e->getMessage();
            throw new RuntimeException(sprintf('%s row #%s: %s', $table, Payload::string($row['id'] ?? '?'), $reason), 0, $e);
        }
    }

    /**
     * The old row as this panel's columns: renamed and missing columns
     * handled, JSON encoded, secrets re-encrypted and admin morphs renamed.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function row(string $table, array $row): array
    {
        $renames = self::RENAMED[$table] ?? [];
        $renamed = array_combine(
            array_map(static fn (string $column): string => $renames[$column] ?? $column, array_keys($row)),
            array_values($row),
        );
        $columns = array_values(array_filter(array_keys($renamed), fn (string $column): bool => $this->hasColumn($table, $column)));
        $out = array_combine($columns, array_map(fn (string $column): mixed => $this->value($table, $column, $renamed[$column]), $columns));
        $out = [...$out, ...array_diff_key(self::DEFAULTS[$table] ?? [], array_filter($out, static fn (mixed $value): bool => $value !== null))];
        if (($table === 'users' || $table === 'admins') && $this->hasColumn($table, 'name') && in_array($out['name'] ?? null, [null, ''], true)) {
            $out['name'] = self::displayName($row);
        }
        if ($table === 'integrations' && isset($out['hidden']) && in_array($out['slug'] ?? null, self::SHOWN_INTEGRATIONS, true)) {
            $out['hidden'] = 0;
        }

        return $out;
    }

    private function value(string $table, string $column, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (in_array($column, self::REENCRYPTED[$table] ?? [], true)) {
            return Crypt::encrypt($this->oldKey()->decrypt(Payload::string($value), false), false);
        }
        if (in_array($column, self::NOW_ENCRYPTED[$table] ?? [], true)) {
            return Crypt::encryptString(self::encode($value) ?? '[]');
        }
        if (is_array($value)) {
            return self::encode($value);
        }
        if (is_bool($value)) {
            return (int) $value;
        }
        if ($value === self::OLD_ADMIN_CLASS && str_ends_with($column, '_type') && ! in_array($table, self::KEEPS_OLD_CLASS_NAMES, true)) {
            return Payload::nullableString(config('auth.providers.admins.model')) ?? $value;
        }

        return $value;
    }

    private function hasColumn(string $table, string $column): bool
    {
        return isset($this->columns($table)[$column]);
    }

    /**
     * @return array<string, array{nullable: bool}>
     */
    private function columns(string $table): array
    {
        if (! isset($this->columns[$table])) {
            $this->columns[$table] = [];
            foreach (Payload::objects(Schema::getColumns($table)) as $column) {
                $this->columns[$table][Payload::string($column['name'] ?? '')] = ['nullable' => Payload::bool($column['nullable'] ?? true) ?? true];
            }
        }

        return $this->columns[$table];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function displayName(array $row): string
    {
        $name = trim(Payload::string($row['first_name'] ?? '').' '.Payload::string($row['last_name'] ?? ''));

        return $name !== '' ? $name : Payload::string($row['email'] ?? '');
    }

    private function oldKey(): Encrypter
    {
        return $this->oldKey ?? throw new RuntimeException('no export is being imported');
    }

    private static function id(mixed $value): int
    {
        return Payload::int($value) ?? 0;
    }

    private static function encrypter(string $key): Encrypter
    {
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if (! is_string($raw) || $raw === '') {
            throw new RuntimeException('the old APP_KEY in the export cannot be read');
        }

        return new Encrypter($raw, Payload::string(config('app.cipher', 'AES-256-CBC')));
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(mixed $value): array
    {
        return Payload::object(is_string($value) && $value !== '' ? json_decode($value, true) : $value);
    }

    private static function encode(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function host(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? trim($host, '[]') : '';
    }

    /**
     * @param  array<mixed>  $value
     * @return list<string>
     */
    private static function strings(array $value): array
    {
        $out = [];
        array_walk_recursive($value, static function (mixed $v) use (&$out): void {
            if (is_string($v) && $v !== '' && strlen($v) < 256) {
                $out[] = $v;
            }
        });

        return $out;
    }
}
