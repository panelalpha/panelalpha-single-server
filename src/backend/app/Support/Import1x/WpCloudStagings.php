<?php

namespace App\Support\Import1x;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The staging sites of a 1.x panel's WP Cloud servers. WP Cloud makes an
 * account per site, so 1.x made a staging as a site of its own account
 * (`applications.staging` names its live site). Here it is the live
 * project's staging (edition-multi `control_panel_stagings`): the server
 * lists it as the staging of its live project, not as a project of its own.
 *
 * The import carries each one that way; a panel imported before it did can
 * link them ({@see self::linkImported()}) from a new export of the old panel
 * or from the report that import saved, which the update after it does by
 * itself.
 */
final class WpCloudStagings
{
    private const string SERVER_TYPE = 'wp-cloud';

    /** Where a WP Cloud site lives (edition-multi `WpCloudServer::HOME`). */
    private const string DOCUMENT_ROOT = '/srv/htdocs';

    /** How an import that did not carry WP Cloud stagings named each one in its report. */
    private const string NOT_CARRIED = '/^Project #\d+ "(?<name>.*)" \((?<domain>[^()]*)\): a staging copy inside the account of project #(?<live>\d+); the site stays on the Engine as a domain of (?<username>\S+)$/';

    /**
     * @param  array<int, array{staging: array<string, mixed>, live_id: int, staging_account: int, live_account: int}>  $links  staging site id => its link
     */
    private function __construct(private readonly array $links) {}

    /** Whether this panel keeps control-panel stagings (Multi Server Business). */
    public static function served(): bool
    {
        return Schema::hasTable('control_panel_stagings');
    }

    /**
     * The 1.x stagings on WP Cloud servers whose live site was not deleted,
     * each in an account of its own.
     */
    public static function of(Export $export): self
    {
        $wpCloud = [];
        foreach ($export->rows('servers') as $server) {
            if (Payload::string($server['type'] ?? null) === self::SERVER_TYPE) {
                $wpCloud[Payload::int($server['id']) ?? 0] = true;
            }
        }
        $accounts = [];
        foreach ($export->rows('server_accounts') as $account) {
            if (($account['deleted_at'] ?? null) === null && isset($wpCloud[Payload::int($account['server_id']) ?? 0]) && Payload::string($account['username'] ?? null) !== '') {
                $accounts[Payload::int($account['id']) ?? 0] = true;
            }
        }
        $sites = [];
        foreach ($export->rows('applications') as $app) {
            if (($app['deleted_at'] ?? null) === null) {
                $sites[Payload::int($app['id']) ?? 0] = $app;
            }
        }

        $links = [];
        foreach ($sites as $id => $site) {
            $live = $sites[Payload::int($site['staging'] ?? null) ?? 0] ?? null;
            $stagingAccount = Payload::int($site['server_account_id'] ?? null) ?? 0;
            $liveAccount = Payload::int($live['server_account_id'] ?? null) ?? 0;
            if ($live !== null && isset($accounts[$stagingAccount], $accounts[$liveAccount]) && $stagingAccount !== $liveAccount) {
                $links[$id] = ['staging' => $site, 'live_id' => Payload::int($live['id']) ?? 0, 'staging_account' => $stagingAccount, 'live_account' => $liveAccount];
            }
        }

        return new self($links);
    }

    /**
     * The WP Cloud stagings an earlier import listed as not carried in the
     * report it saved: all this panel knows of them once the 1.x export is
     * gone. The report names each staging's account and its live project.
     *
     * @param  list<string>  $notCarried
     */
    public static function ofReport(array $notCarried): self
    {
        $links = [];
        foreach ($notCarried as $line) {
            $link = preg_match(self::NOT_CARRIED, $line, $match) === 1 ? self::reportedLink($match['name'], $match['domain'], (int) $match['live'], $match['username']) : null;
            if ($link !== null) {
                $links[$link['staging_account']] = $link;
            }
        }

        return new self($links);
    }

    /**
     * The stagings the report of this panel's last import names as not
     * carried ({@see self::ofReport()}); null when no import saved one.
     *
     * @throws \JsonException
     */
    public static function ofSavedReport(): ?self
    {
        $file = storage_path(Report::FILE);
        if (! is_file($file)) {
            return null;
        }
        $report = Payload::object(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));

        return self::ofReport(Payload::strings($report['not_carried'] ?? []));
    }

    /** The live site of a WP Cloud staging, or null for any other site. */
    public function liveOf(int $siteId): ?int
    {
        return isset($this->links[$siteId]) ? $this->links[$siteId]['live_id'] : null;
    }

    /**
     * The `control_panel_stagings` rows of the stagings whose accounts became
     * `control_panel_accounts` (old account id => engine id and username).
     *
     * @param  array<int, array{engine_id: int, username: string}>  $accounts
     * @return list<array<string, mixed>>
     */
    public function rows(array $accounts): array
    {
        $rows = [];
        foreach ($this->links as $link) {
            $staging = $accounts[$link['staging_account']] ?? null;
            $live = $accounts[$link['live_account']] ?? null;
            if ($staging !== null && $live !== null && $staging['engine_id'] === $live['engine_id']) {
                $rows[] = self::row($staging['engine_id'], $staging['username'], $live['username'], $link['staging']);
            }
        }

        return $rows;
    }

    /**
     * Link the stagings of a panel imported before the import carried them:
     * each gets its `control_panel_stagings` row, and the project the import
     * made of its account becomes the staging site it was in 1.x. The next
     * sync lists it under its live project.
     *
     * @return list<string> what was linked
     */
    public function linkImported(): array
    {
        $linked = [];
        foreach ($this->rows(self::importedAccounts()) as $row) {
            $line = self::link($row);
            if ($line !== null) {
                $linked[] = $line;
            }
        }

        return $linked;
    }

    /**
     * Link one staging whose live project and own project were imported and
     * which has no `control_panel_stagings` row yet.
     *
     * @param  array<string, mixed>  $row
     */
    private static function link(array $row): ?string
    {
        $live = DB::table('applications')->where('id', $row['live_id'])->where('engine_id', $row['engine_id'])->where('engine_username', $row['account'])->exists();
        if (! $live || DB::table('control_panel_stagings')->where('engine_id', $row['engine_id'])->where('username', $row['username'])->exists()) {
            return null;
        }
        $project = Payload::int(DB::table('applications')->where('engine_id', $row['engine_id'])->where('engine_username', $row['username'])->value('id'));
        if ($project === null) {
            return null;
        }
        DB::table('control_panel_stagings')->insert(self::stagingColumns($row));
        DB::table('applications')->where('id', $project)
            ->update(['staging_of_id' => $row['live_id'], 'name' => $row['name'], 'type' => $row['type'], 'updated_at' => now()]);

        return sprintf('Project #%d "%s" (%s) is the staging of project #%d again', $project, Payload::string($row['name']), Payload::string($row['domain']), Payload::int($row['live_id']));
    }

    /**
     * A reported staging whose live project is on a WP Cloud server and whose
     * own account is another account there.
     *
     * @return array{staging: array<string, mixed>, live_id: int, staging_account: int, live_account: int}|null
     */
    private static function reportedLink(string $name, string $domain, int $liveId, string $username): ?array
    {
        $live = DB::table('applications')->join('engines', 'engines.id', '=', 'applications.engine_id')
            ->where('applications.id', $liveId)->where('engines.type', self::SERVER_TYPE)
            ->first(['applications.engine_id', 'applications.engine_username']);
        if ($live === null) {
            return null;
        }
        $liveUsername = Payload::string($live->engine_username);
        $accounts = DB::table('control_panel_accounts')->where('engine_id', $live->engine_id)
            ->whereIn('username', [$liveUsername, $username])->pluck('id', 'username')->all();
        $stagingAccount = Payload::int($accounts[$username] ?? null);
        $liveAccount = Payload::int($accounts[$liveUsername] ?? null);
        if ($stagingAccount === null || $liveAccount === null || $stagingAccount === $liveAccount) {
            return null;
        }

        return ['staging' => ['staging' => $liveId, 'name' => $name, 'domain' => $domain], 'live_id' => $liveId, 'staging_account' => $stagingAccount, 'live_account' => $liveAccount];
    }

    /**
     * The row without what only {@see self::linkImported()} reads.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function stagingColumns(array $row): array
    {
        return array_diff_key($row, array_flip(['live_id', 'name', 'type']));
    }

    /**
     * @return array<int, array{engine_id: int, username: string}>
     */
    private static function importedAccounts(): array
    {
        $accounts = [];
        foreach (DB::table('control_panel_accounts')->get(['id', 'engine_id', 'username']) as $account) {
            $accounts[(int) $account->id] = ['engine_id' => (int) $account->engine_id, 'username' => Payload::string($account->username)];
        }

        return $accounts;
    }

    /**
     * @param  array<string, mixed>  $site
     * @return array<string, mixed>
     */
    private static function row(int $engineId, string $username, string $account, array $site): array
    {
        return [
            'engine_id' => $engineId,
            'username' => $username,
            'account' => $account,
            'kind' => 'staging',
            'domain' => Payload::string($site['domain'] ?? null),
            'document_root' => self::DOCUMENT_ROOT,
            'status' => 'active',
            'created_at' => $site['created_at'] ?? now(),
            'updated_at' => $site['updated_at'] ?? now(),
            'live_id' => Payload::int($site['staging'] ?? null),
            'name' => Payload::string($site['name'] ?? null),
            'type' => Payload::string($site['type'] ?? null) ?: 'wordpress',
        ];
    }
}
