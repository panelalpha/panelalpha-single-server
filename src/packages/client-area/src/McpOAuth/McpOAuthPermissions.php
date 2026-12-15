<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiCatalogue;

/**
 * The tool choice on the consent page, made from the tools a user MCP key
 * reaches (the panel's own and the Engine's, {@see UserApiCatalogue::mcp()}):
 * an access level and the areas the client may work in.
 *
 * An area is a group of toolsets (the panel tool's `TOOLSET`, the OpenAPI tag
 * an Engine tool is filed under); a toolset this list does not know yet falls
 * into `other`, so a tool added later is offered rather than silently out of
 * reach.
 */
final class McpOAuthPermissions
{
    public const FULL = 'full';

    public const NO_DELETE = 'no_delete';

    public const READ = 'read';

    /** The access levels, widest first. */
    public const ACCESS = [self::FULL, self::NO_DELETE, self::READ];

    public const OTHER = 'other';

    /** Area => the Engine toolsets in it. */
    private const AREAS = [
        'projects' => [
            'projects', 'projectsettings', 'deploy', 'deploys', 'deploy-log', 'deploy-cancel', 'tasks', 'containers', 'git',
            'uploads', 'tunnels', 'lighthouse', 'bugreports', 'engine', 'go', 'thumbnail', 'source', 'staging', 'push',
            'push-to-staging', 'clone', 'change-domain', 'labels', 'onboarding', 'env-vars', 'limits', 'services',
            'site-password', 'project-settings', 'resources', 'overlay', 'suspension', 'project-delete',
        ],
        'domains' => ['domains', 'domainacme', 'sslcertificates', 'cdn', 'proxyrules', 'domainlogfiles', 'dns', 'cloudflare'],
        'databases' => ['mysqldatabases', 'mysqlusers', 'mysqlprivileges', 'mysqlserver', 'phpmyadmin'],
        'files' => ['files', 'ftpaccounts', 'sftpaccounts', 'ssh'],
        'php' => ['php', 'domainphp', 'cronjobs', 'php-logs'],
        'backups' => ['backups', 'backupcontainers', 'backup-schedule'],
        'wordpress' => ['wpcli', 'wordpressmigrations', 'appusers', 'app-users', 'wp'],
        'email' => ['email'],
        'security' => ['firewall', 'modsecurity', 'ipmanagement', 'secretvault'],
        'usage' => ['usage', 'servermetrics', 'system', 'bandwidth', 'monitoring'],
        'account' => ['account', 'billing', 'reseller', 'shared-access', 'collaboration'],
        'server' => ['server'],
    ];

    /** Toolsets by prefix: every `wp-…` toolset is WordPress. */
    private const AREA_PREFIXES = ['wp-' => 'wordpress'];

    /**
     * @param  list<array<string, mixed>>  $catalogue  the tools: `name`, `toolset`, `access`, `deletes`
     */
    public function __construct(private readonly array $catalogue) {}

    /**
     * The areas a token can be given, in this class's order, each with how
     * many tools each access level leaves in it.
     *
     * @return list<array{key: string, tools: array<string, int>}>
     */
    public function areas(): array
    {
        /** @var array<string, array<string, int>> $counts */
        $counts = [];
        foreach ($this->tools() as $tool) {
            $counts[$tool['area']] ??= array_fill_keys(self::ACCESS, 0);
            foreach (self::ACCESS as $access) {
                if (self::allows($access, $tool)) {
                    $counts[$tool['area']][$access]++;
                }
            }
        }

        $areas = [];
        foreach ([...array_keys(self::AREAS), self::OTHER] as $key) {
            if (isset($counts[$key])) {
                $areas[] = ['key' => $key, 'tools' => $counts[$key]];
            }
        }

        return $areas;
    }

    /**
     * The tools on offer, in the Engine's order, each with its area.
     *
     * @return list<array{name: string, toolset: string, access: string, deletes: bool, project_scoped: bool, area: string}>
     */
    public function offered(): array
    {
        return array_map(static fn (array $tool): array => [
            'name' => $tool['name'],
            'toolset' => $tool['toolset'],
            'access' => $tool['access'],
            'deletes' => $tool['deletes'],
            'project_scoped' => true,
            'area' => $tool['area'],
        ], $this->tools());
    }

    /**
     * The tools for an access level in some areas, sorted; null when that is
     * every tool (full access in every area) and `$openEnded`, so the token
     * also reaches the tools the Engine adds later. An empty list means the
     * choice leaves no tool at all.
     *
     * @param  list<string>  $areas
     * @return list<string>|null
     */
    public function commandsFor(string $access, array $areas, bool $openEnded = true): ?array
    {
        $offered = array_column($this->areas(), 'key');
        if ($openEnded && $access === self::FULL && array_diff($offered, $areas) === []) {
            return null;
        }

        $names = [];
        foreach ($this->tools() as $tool) {
            if (in_array($tool['area'], $areas, true) && self::allows($access, $tool)) {
                $names[] = $tool['name'];
            }
        }

        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param  array{name: string, toolset: string, area: string, access: string, deletes: bool}  $tool
     */
    private static function allows(string $access, array $tool): bool
    {
        return match ($access) {
            self::FULL => true,
            self::NO_DELETE => ! $tool['deletes'],
            // A secret (a read that hands out a credential) is not a read here,
            // as in the Engine's own readonly mode.
            self::READ => $tool['access'] === 'read',
            default => false,
        };
    }

    /**
     * @return list<array{name: string, toolset: string, area: string, access: string, deletes: bool}>
     */
    private function tools(): array
    {
        $tools = [];
        foreach ($this->catalogue as $tool) {
            $name = Payload::nullableString($tool['name'] ?? null);
            if ($name === null || $name === '') {
                continue;
            }

            $toolset = Payload::string($tool['toolset'] ?? '');
            $tools[] = [
                'name' => $name,
                'toolset' => $toolset,
                'area' => self::areaOf($toolset),
                'access' => Payload::string($tool['access'] ?? ''),
                'deletes' => ($tool['deletes'] ?? true) !== false,
            ];
        }

        return $tools;
    }

    private static function areaOf(string $toolset): string
    {
        foreach (self::AREAS as $area => $toolsets) {
            if (in_array($toolset, $toolsets, true)) {
                return $area;
            }
        }
        foreach (self::AREA_PREFIXES as $prefix => $area) {
            if (str_starts_with($toolset, $prefix)) {
                return $area;
            }
        }

        return self::OTHER;
    }
}
