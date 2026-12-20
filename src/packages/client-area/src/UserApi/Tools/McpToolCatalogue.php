<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * The MCP tools the panel defines ({@see McpTool}): every tool `<panel>/mcp`
 * lists and runs. No Engine tool is passed through; a call by an Engine
 * tool's name is refused, naming the panel's tool for it where there is one
 * ({@see refusalOf()}).
 *
 * One instance per application (a singleton): the Client Area's own tools are
 * {@see TOOLS}, and a package adds its own from its service provider's
 * `boot()` ({@see register()}): an edition the tools of its Client Area
 * routes, the Free-only package the owner's server management; a package
 * takes out the ones its edition does not offer ({@see withdraw()}). A
 * package also names the Client Area routes of its own that are never an MCP
 * tool, with the reason ({@see exclude()}); the route coverage test holds
 * every signed-in route to a tool or one of those reasons.
 */
final class McpToolCatalogue
{
    /** @var list<class-string<McpTool>> */
    public const array TOOLS = [
        ProjectListTool::class,
        ServiceListTool::class,
        ProjectDeleteTool::class,
        TaskListTool::class,
        TaskGetTool::class,
        TaskLogListTool::class,
        TaskCancelTool::class,
        CronJobListTool::class,
        CronJobCreateTool::class,
        CronJobUpdateTool::class,
        CronJobDeleteTool::class,
        DomainListTool::class,
        DomainCreateTool::class,
        DomainUpdateTool::class,
        DomainDeleteTool::class,
        DomainSetPrimaryTool::class,
        SiteProtectionGetTool::class,
        SitePasswordSetTool::class,
        SitePasswordRemoveTool::class,
        IpAccessRuleAddTool::class,
        IpAccessRuleDeleteTool::class,
        CloudflareTunnelGetTool::class,
        CloudflareTunnelTokenSetTool::class,
        CloudflareTunnelTokenDeleteTool::class,
        CloudflareTunnelCreateTool::class,
        CloudflareTunnelDeleteTool::class,
        PhpVersionListTool::class,
        DomainPhpVersionGetTool::class,
        DomainPhpVersionSetTool::class,
        DomainPhpDirectivesGetTool::class,
        DomainPhpDirectivesSetTool::class,
        SslCertGetTool::class,
        SslCertDetectTool::class,
        SslCertRequestTool::class,
        SslCertInstallTool::class,
        SslCertRemoveTool::class,
        SslSettingsGetTool::class,
        SslSettingsSetTool::class,
        SslProviderListTool::class,
        MysqlDatabaseListTool::class,
        MysqlDatabaseCreateTool::class,
        MysqlDatabaseRenameTool::class,
        MysqlDatabaseDeleteTool::class,
        MysqlUserListTool::class,
        MysqlUserCreateTool::class,
        MysqlUserUpdateTool::class,
        MysqlUserDeleteTool::class,
        MysqlPrivilegesGetTool::class,
        MysqlPrivilegesSetTool::class,
        MysqlPrivilegesRevokeTool::class,
        MysqlServerInfoTool::class,
        PhpMyAdminSsoTokenCreateTool::class,
        FtpAccountListTool::class,
        FtpAccountCreateTool::class,
        FtpAccountUpdateTool::class,
        FtpAccountDeleteTool::class,
        FtpServerInfoTool::class,
        SftpAccountListTool::class,
        SftpAccountCreateTool::class,
        SftpAccountUpdateTool::class,
        SftpAccountDeleteTool::class,
        SftpServerInfoTool::class,
        SftpSessionKillAllTool::class,
        ProjectGetTool::class,
        ProjectSourceGetTool::class,
        AppHealthCheckTool::class,
        AppCredentialsGetTool::class,
        ProjectActivityLogListTool::class,
        ProjectRebuildTool::class,
        DeployCancelTool::class,
        ProjectInstallRetryTool::class,
        DeployListTool::class,
        DeployLogLiveTool::class,
        DeployLogGetTool::class,
        ProjectCopyTool::class,
        ProjectCreateFromBackupTool::class,
        ProjectPreviewCreateTool::class,
        ProjectScreenshotRefreshTool::class,
        ProjectScreenshotRefreshStatusTool::class,
        ProjectCollaborationLinkTool::class,
        PhpErrorLogGetTool::class,
        WebserverLogListTool::class,
        WebserverLogGetTool::class,
        ProjectBandwidthTool::class,
        ProjectReportDomainsTool::class,
        ProjectVisitorsReportTool::class,
        ProjectVisitorsBreakdownTool::class,
        GitStatusTool::class,
        GitBranchesTool::class,
        GitCommitsTool::class,
        GitHistoryListTool::class,
        GitConnectTool::class,
        GitUpdateCredentialsTool::class,
        GitDisconnectTool::class,
        GitChangeBranchTool::class,
        GitAutoDeployTool::class,
        GitDeployTool::class,
        GitDeployKeyShowTool::class,
        GitDeployKeyCreateTool::class,
        GitDeployKeyDeleteTool::class,
        GitDriftIgnoreTool::class,
        GitEnvExampleTool::class,
        GitPullTool::class,
        GitPushTool::class,
        GitRepairTool::class,
        GitRevertTool::class,
        StagingPreCheckTool::class,
        ProjectStagingTool::class,
        StagingRetryTool::class,
        PushToLivePreviewTool::class,
        PushToLiveTool::class,
        PushToStagingPreviewTool::class,
        PushToStagingTool::class,
        AppUserListTool::class,
        AppRoleListTool::class,
        AppUserCreateTool::class,
        AppUserDeleteTool::class,
        AppUserResetPasswordTool::class,
        AppUserSsoCreateTool::class,
        LabelListTool::class,
        LabelCreateTool::class,
        LabelDeleteTool::class,
        ProjectLabelAddTool::class,
        ProjectLabelRemoveTool::class,
        ProjectDomainOptionsTool::class,
        ProjectDomainChangeTool::class,
        ProjectSubdomainChangeTool::class,
        DnsAlertsEnableTool::class,
        DnsAlertsDisableTool::class,
        ProjectLimitsSetTool::class,
        FileManagerInfoTool::class,
        FileListTool::class,
        FileContentsTool::class,
        FileMkdirTool::class,
        FileCreateTool::class,
        FileWriteTool::class,
        FileUploadTool::class,
        FileDeleteTool::class,
        FileMoveTool::class,
        FilePasteTool::class,
        FileZipTool::class,
        FileUnzipTool::class,
        WpInstallationGetTool::class,
        WpUpdateListTool::class,
        WpCoreUpdateTool::class,
        WpCacheFlushTool::class,
        WpSiteNameSetTool::class,
        WpDebugGetTool::class,
        WpDebugSetTool::class,
        WpMaintenanceGetTool::class,
        WpMaintenanceSetTool::class,
        WpEdgeCacheGetTool::class,
        WpEdgeCacheSetTool::class,
        WpEdgeCachePurgeTool::class,
        WpEdgeCacheDefensiveModeSetTool::class,
        WpIndexingGetTool::class,
        WpIndexingSetTool::class,
        WpAutoUpdateGetTool::class,
        WpAutoUpdateSetTool::class,
        WpMcpGetTool::class,
        WpMcpEnableTool::class,
        WpMcpDisableTool::class,
        WpConfigListTool::class,
        WpConfigCreateTool::class,
        WpConfigSetTool::class,
        WpConfigDeleteTool::class,
        WpPluginListTool::class,
        WpPluginFeaturedTool::class,
        WpPluginSearchTool::class,
        WpPluginInstallTool::class,
        WpPluginActivateTool::class,
        WpPluginDeactivateTool::class,
        WpPluginUpdateTool::class,
        WpPluginDeleteTool::class,
        WpThemeListTool::class,
        WpThemeFeaturedTool::class,
        WpThemeSearchTool::class,
        WpThemeInstallTool::class,
        WpThemeActivateTool::class,
        WpThemeUpdateTool::class,
        WpThemeDeleteTool::class,
        WpUserListTool::class,
        WpUserCreateTool::class,
        WpUserUpdateTool::class,
        WpUserDeleteTool::class,
        WpUserPasswordResetTool::class,
        WpUserSsoCreateTool::class,
        BackupListTool::class,
        BackupRestorableListTool::class,
        BackupCreateTool::class,
        BackupRestoreTool::class,
        BackupLatestGetTool::class,
        BackupRestoreLatestTool::class,
        BackupDeleteTool::class,
        BackupScheduleGetTool::class,
        BackupScheduleSetTool::class,
        WpLogGetTool::class,
        AccountUpdateTool::class,
        NotificationListTool::class,
        NotificationMarkReadTool::class,
        NotificationDeleteTool::class,
        NotificationClearTool::class,
        GoStatusTool::class,
        GoAppListTool::class,
        GoAppSearchTool::class,
        GoCategoryListTool::class,
        GoAppGetTool::class,
        ProjectUsageTool::class,
        ServerMetricsTool::class,
        EnvFileMetaTool::class,
        EnvFileGetTool::class,
        EnvFileSetTool::class,
        ContainerListTool::class,
        ContainerProjectActionTool::class,
        ContainerServiceActionTool::class,
        ContainerServiceLogsTool::class,
        ProxyRuleListTool::class,
        ProxyRuleCreateTool::class,
        ProxyRuleUpdateTool::class,
        ProxyRuleDeleteTool::class,
        ServiceOptionsTool::class,
        ServiceDomainListTool::class,
        ServiceDomainCheckTool::class,
        ServiceDomainVerifyTool::class,
        ServiceDomainResolveTool::class,
        ServiceDomainCreateTool::class,
        ProjectDeployTool::class,
        ProjectDeployKeyCreateTool::class,
        ProjectFilesUploadTool::class,
        ProjectDeployUploadTool::class,
        WpInstallTool::class,
        WpVersionListTool::class,
        OnboardingThemeListTool::class,
        DomainCertificateCheckTool::class,
        ProjectCertificateByUrlTool::class,
        GitRepositoryTestTool::class,
        SourceRefsTool::class,
        GitRepositoryEnvExampleTool::class,
        ImportUrlTestTool::class,
        ImportDomainCreateTool::class,
        ImportConnectionTestTool::class,
        ImportStartTool::class,
        ImportRetryTool::class,
        Vault\VaultSecretCreateTool::class,
        Vault\VaultSecretListTool::class,
        Vault\VaultSecretStatusTool::class,
        Vault\VaultSecretDeleteTool::class,
        // The Engine operations the Client Area has no route for (EngineTool).
        Engine\FileExistsTool::class,
        Engine\FileStatTool::class,
        Engine\FileChmodTool::class,
        Engine\FileFetchTool::class,
        Engine\FileMoveContentsTool::class,
        Engine\WpCliRunTool::class,
        Engine\WpSearchReplaceTool::class,
        Engine\WpDatabaseExportTool::class,
        Engine\WpDatabaseImportTool::class,
        Engine\WpOptionListTool::class,
        Engine\WpOptionGetTool::class,
        Engine\WpOptionSetTool::class,
        Engine\WpLanguageSetTool::class,
        Engine\WpAppPasswordListTool::class,
        Engine\WpAppPasswordCreateTool::class,
        Engine\WpAppPasswordDeleteTool::class,
        Engine\WpPluginGetTool::class,
        Engine\WpPluginIsInstalledTool::class,
        Engine\WpThemeGetTool::class,
        Engine\WpThemeIsInstalledTool::class,
        Engine\WpCoreStatusTool::class,
        Engine\WpCoreCheckUpdateTool::class,
        Engine\WpCoreDownloadTool::class,
        Engine\WpCoreInstallTool::class,
        Engine\SshRunTool::class,
        Engine\GitDeployHookCreateTool::class,
        Engine\GitDeployHookShowTool::class,
        Engine\GitDeployHookRotateTool::class,
        Engine\GitDeployHookDeleteTool::class,
        Engine\EnvVarListTool::class,
        Engine\EnvVarSetTool::class,
        Engine\TunnelListTool::class,
        Engine\TunnelCreateTool::class,
        Engine\TunnelDeleteTool::class,
        Engine\CdnGetTool::class,
        Engine\CdnPurgeTool::class,
        Engine\CdnSecurityLevelSetTool::class,
        Engine\DomainMailDnsGetTool::class,
        Engine\SslCertListTool::class,
        Engine\SslCheckTool::class,
        Engine\MysqlDatabaseGetTool::class,
        Engine\MysqlUserGetTool::class,
        Engine\MysqlUserRenameTool::class,
        Engine\MysqlUserChangePasswordTool::class,
        Engine\SftpSessionKillTool::class,
        Engine\PhpIniGetTool::class,
        Engine\PhpIniSetTool::class,
        Engine\ProjectMetricsHistoryTool::class,
        Engine\ContainerMetricsTool::class,
        Engine\ProjectInspectTool::class,
        Engine\ProjectPushDiffTool::class,
        Engine\BackupGetTool::class,
        Engine\BackupScheduleDeleteTool::class,
        Engine\AppInfoTool::class,
        Engine\AppInstallTool::class,
        Engine\FileDownloadTool::class,
        Engine\BackupItemDownloadTool::class,
        Engine\DomainLogDownloadTool::class,
        Engine\ProjectPasswordSetTool::class,
        Engine\ProjectPasswordUnsetTool::class,
        Engine\ProjectSettingListTool::class,
        Engine\ProjectSettingGetTool::class,
        Engine\ProjectSettingSetTool::class,
        Engine\ProjectSettingDeleteTool::class,
        Engine\WpUserPasswordSetTool::class,
        Engine\WpConfigGetTool::class,
        Engine\DeployLogReadTool::class,
        Engine\DomainGetTool::class,
        Engine\DomainBandwidthTool::class,
        Engine\DomainVisitorsTool::class,
        Engine\DomainVisitorsBreakdownTool::class,
        Engine\DomainLogListTool::class,
    ];

    /**
     * The Engine's MCP tools a panel tool does under its own name, through
     * the Client Area: a call by the Engine's name is pointed at the panel's.
     *
     * @var array<string, list<string>> Engine tool => the panel's tools
     */
    public const array ENGINE_DUPLICATES = [
        'file_copy' => ['file_paste'],
        'project_push' => ['push_to_live', 'push_to_staging'],
        'project_clone' => ['project_copy'],
        'project_deploy_archive' => ['project_deploy_upload'],
        'project_source_attach' => ['git_connect'],
        'project_source_set' => ['git_connect', 'project_deploy_upload', 'project_copy'],
        'project_create' => ['service_domain_create', 'project_deploy'],
        'project_update' => ['project_limits_set'],
        'project_create_sync' => ['service_domain_create', 'project_deploy'],
        'project_list_all' => ['project_list'],
        'project_list_summary' => ['project_list'],
        'upload_create' => ['project_deploy_upload', 'project_files_upload'],
    ];

    /**
     * The Engine's tools no key of a paid edition calls, and why.
     * Suspending a project and its overlay are the server administrator's: the
     * Admin Area reaches them through its server API. The Free owner runs the
     * server, so the Free edition registers its own tools for the overlay
     * and the restore into a new project ({@see register()}), which then
     * answer instead; suspending stays a paid edition's. The Engine's migrator
     * plugin zip is refused in every edition.
     *
     * @var array<string, string> Engine tool => why no key calls it
     */
    public const array ENGINE_REFUSED = [
        'project_suspend' => self::ADMINISTRATOR,
        'project_unsuspend' => self::ADMINISTRATOR,
        'project_overlay_get' => self::ADMINISTRATOR,
        'project_overlay_set' => self::ADMINISTRATOR,
        'project_overlay_delete' => self::ADMINISTRATOR,
        'backup_restore_into' => 'Restoring a backup straight into a new project would make a project the panel has no record of; project_create_from_backup makes one on your service, and backup_restore restores a backup over its own project.',
        'wordpress_migration_package_create' => 'A WordPress import logs into the old site\'s wp-admin, where the Engine installs PanelAlpha Migrator itself; there is no plugin package to hand out.',
    ];

    /**
     * The Engine's tools of the server itself rather than of a project: the
     * server administrator's, in the Admin Area. The Free owner runs the
     * server, so the Free edition registers its own tool for each but the
     * server metrics ({@see AccountEngineTool}), which then answers instead.
     * The secret vault's entries are a project's in every edition
     * ({@see Vault\VaultTool}); only its server-wide view and deploy keys are here.
     *
     * @var list<string>
     */
    public const array ENGINE_SERVER_TOOLS = [
        'metrics_latest',
        'acme_challenge_create',
        'acme_challenge_delete',
        'acme_challenge_delete_all',
        'acme_challenge_get',
        'acme_challenge_list',
        'backup_container_create',
        'backup_container_delete',
        'backup_container_get',
        'backup_container_list',
        'backup_container_test',
        'backup_container_update',
        'bug_report_create',
        'domain_find',
        'firewall_disable',
        'firewall_enable',
        'firewall_log_list',
        'firewall_reload',
        'firewall_rule_create',
        'firewall_rule_delete',
        'firewall_rule_list',
        'firewall_rule_update',
        'firewall_status',
        'firewall_trusted_add',
        'firewall_trusted_delete',
        'firewall_trusted_list',
        'ip_assign',
        'ip_assigned_list',
        'ip_subnet_create',
        'ip_subnet_delete',
        'ip_subnet_list',
        'ip_unassign',
        'lighthouse_report_create',
        'metrics_current',
        'metrics_history',
        'metrics_last_12_hours',
        'metrics_last_5_minutes',
        'metrics_last_hour',
        'metrics_last_hour_averages',
        'modsec_audit_log_download',
        'modsec_audit_log_list',
        'modsec_audit_log_tail',
        'modsec_custom_rules_get',
        'modsec_custom_rules_set',
        'modsec_mode_get',
        'modsec_mode_set',
        'modsec_ruleset_configs_set',
        'modsec_ruleset_disable',
        'modsec_ruleset_enable',
        'modsec_ruleset_list',
        'project_verify_name',
        'proxy_rule_get',
        'source_inspect',
        'system_api_access_allow',
        'system_api_access_deny',
        'system_api_access_list',
        'system_api_access_rotate',
        'system_backup_settings_get',
        'system_backup_settings_set',
        'system_build_cache_build',
        'system_build_cache_list',
        'system_build_cache_remove',
        'system_egress_list',
        'system_egress_unblock',
        'system_engine_address_get',
        'system_engine_address_set',
        'system_engine_cert_request',
        'system_exim_config_get',
        'system_exim_config_set',
        'system_image_create',
        'system_image_delete',
        'system_image_get',
        'system_image_list',
        'system_image_refresh',
        'system_image_update',
        'system_info',
        'system_overlay_delete',
        'system_overlay_get',
        'system_overlay_set',
        'system_prewarm_get',
        'system_prewarm_set',
        'system_sites_db_get',
        'system_sites_db_set',
        'system_ssl_config_get',
        'system_ssl_config_set',
        'system_telemetry_get',
        'system_telemetry_set',
        'system_test_email_send',
        'system_update',
        'system_update_check',
        'system_webserver_change',
        'system_webserver_config_set',
        'system_webserver_password_reset',
        'upload_delete',
        'upload_get',
        'vault_config_get',
        'vault_deploy_key_create',
        'wordpress_migration_cancel',
        'wordpress_migration_create',
        'wordpress_migration_delete',
        'wordpress_migration_get',
        'wordpress_migration_resume',
        'wordpress_migration_test',
    ];

    public const string ADMINISTRATOR = 'This is the server administrator\'s, in the Admin Area; it is not offered to a key.';

    /**
     * The Client Area's own routes that are never a tool: what signs in,
     * mints a key or a session, changes the key the caller holds, or only
     * changes what the browser shows.
     *
     * @var array<string, string> route name => reason
     */
    public const array EXCLUDED_ROUTES = [
        'mcp.tokens.index' => self::OWN_KEYS,
        'mcp.tokens.store' => self::OWN_KEYS,
        'mcp.tokens.activity' => self::OWN_KEYS,
        'mcp.tokens.commands' => self::OWN_KEYS,
        'mcp.tokens.projects' => self::OWN_KEYS,
        'mcp.tokens.revoke' => self::OWN_KEYS,
        'mcp.tokens.destroy' => self::OWN_KEYS,
        'user-api.status' => self::OWN_KEYS,
        'user-api.tokens.index' => self::OWN_KEYS,
        'user-api.tokens.store' => self::OWN_KEYS,
        'user-api.tokens.permissions' => self::OWN_KEYS,
        'user-api.tokens.projects' => self::OWN_KEYS,
        'user-api.projects' => self::OWN_KEYS,
        'user-api.tokens.revoke' => self::OWN_KEYS,
        'user-api.tokens.destroy' => self::OWN_KEYS,
        'user-api.activity' => self::OWN_KEYS,
        'user-api.catalogue' => self::OWN_KEYS,
        'user-api.openapi' => self::OWN_KEYS,
        'mcp.oauth-consent.show' => 'The OAuth consent is the user\'s own decision in the browser.',
        'mcp.oauth-consent.store' => 'The OAuth consent is the user\'s own decision in the browser.',
        // The login itself is `app_credentials_get`; this only hides the
        // browser's popup, so no key needs it.
        'client-area.projects.app_credentials.dismiss' => 'It only hides the Client Area\'s access details popup, a choice the user makes in the browser.',
    ];

    public const string OWN_KEYS = 'API and MCP keys are managed by the user in the browser, never by a key.';

    /** @var list<class-string<McpTool>> */
    private array $tools = self::TOOLS;

    /** @var array<string, string> */
    private array $excluded = self::EXCLUDED_ROUTES;

    /** @var array<string, list<string>> Engine tool => a package's tools */
    private array $pointed = [];

    /**
     * Add a package's tools; a tool of a name already taken replaces it.
     *
     * @param  class-string<McpTool>  ...$classes
     */
    public function register(string ...$classes): void
    {
        foreach ($classes as $class) {
            $this->tools = array_values(array_filter($this->tools, static fn (string $tool): bool => $tool::NAME !== $class::NAME));
            $this->tools[] = $class;
        }
    }

    /**
     * Take tools out of this panel's catalogue: an edition that does not offer
     * them mounts no route for them, and a call by their name is refused as
     * for any tool the catalogue has not got ({@see refusal()}).
     */
    public function withdraw(string ...$names): void
    {
        $this->tools = array_values(array_filter($this->tools, static fn (string $tool): bool => ! in_array($tool::NAME, $names, true)));
    }

    /**
     * Point a call by an Engine tool's name at a package's tools that do it
     * under their own, as {@see ENGINE_DUPLICATES} does for the panel's.
     *
     * @param  array<string, list<string>>  $duplicates  Engine tool => the package's tools
     */
    public function point(array $duplicates): void
    {
        $this->pointed = [...$this->pointed, ...$duplicates];
    }

    /**
     * Every Engine tool a call by whose name is pointed at the panel's tools.
     *
     * @return array<string, list<string>> Engine tool => the panel's tools
     */
    public function duplicates(): array
    {
        return [...self::ENGINE_DUPLICATES, ...$this->pointed];
    }

    /**
     * Name a package's Client Area routes that are never a tool.
     *
     * @param  array<string, string>  $routes  route name => reason
     */
    public function exclude(array $routes): void
    {
        $this->excluded = [...$this->excluded, ...$routes];
    }

    /**
     * @return list<class-string<McpTool>>
     */
    public function classes(): array
    {
        return $this->tools;
    }

    public function has(string $name): bool
    {
        return $this->classOf($name) !== null;
    }

    /**
     * @return class-string<McpTool>|null
     */
    public function classOf(string $name): ?string
    {
        foreach ($this->tools as $class) {
            if ($class::NAME === $name) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Why a tool the catalogue has no class for is refused: an Engine tool
     * the panel does under its own name points at the panel's
     * ({@see ENGINE_DUPLICATES}, or a package's {@see point()}), one no key
     * calls says why ({@see ENGINE_REFUSED}), and any other name is unknown.
     */
    public function refusal(string $tool): UserApiRefusal
    {
        $panel = $this->pointed[$tool] ?? null;

        return $panel !== null ? self::pointedAt($tool, $panel) : self::refusalOf($tool);
    }

    /**
     * {@see refusal()} without a package's pointers ({@see point()}).
     */
    public static function refusalOf(string $tool): UserApiRefusal
    {
        $panel = self::ENGINE_DUPLICATES[$tool] ?? null;
        if ($panel !== null) {
            return self::pointedAt($tool, $panel);
        }
        $refused = self::ENGINE_REFUSED[$tool] ?? (in_array($tool, self::ENGINE_SERVER_TOOLS, true) ? self::ADMINISTRATOR : null);
        if ($refused !== null) {
            return UserApiRefusal::forbidden("{$tool}: {$refused}");
        }

        return UserApiRefusal::notFound("There is no tool {$tool}: search_tools finds the tools you can call.");
    }

    /**
     * @param  list<string>  $panel  the panel's tools that do what the Engine's tool does
     */
    private static function pointedAt(string $tool, array $panel): UserApiRefusal
    {
        return UserApiRefusal::notFound("{$tool} is the panel's ".implode(' or ', $panel).': call that instead.');
    }

    /**
     * Every tool as `tools/list` describes it.
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        return array_map(static fn (string $class): array => $class::described(), $this->tools);
    }

    /**
     * Every tool as the token permission catalogue lists it.
     *
     * @return list<array{name: string, toolset: string, method: string, access: string, deletes: bool, summary: string, panel: true}>
     */
    public function rows(): array
    {
        return array_map(static fn (string $class): array => $class::row(), $this->tools);
    }

    /**
     * The Client Area routes the tools run.
     *
     * @return list<string>
     */
    public function routes(): array
    {
        $routes = [];
        foreach ($this->tools as $class) {
            $route = self::routeOf($class);
            if ($route !== null) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    /**
     * The tool that runs a Client Area route, when one does: how a REST
     * operation is described by the tool for the same route.
     *
     * @return class-string<McpTool>|null
     */
    public function toolOfRoute(string $route): ?string
    {
        foreach ($this->tools as $class) {
            if (self::routeOf($class) === $route) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The name of the Client Area route a tool runs: the route a
     * {@see RouteTool} calls, or the tool's own ({@see ProjectToolRoutes});
     * null for a tool with neither.
     *
     * @param  class-string<McpTool>  $class
     */
    public static function routeOf(string $class): ?string
    {
        if (is_subclass_of($class, RouteTool::class)) {
            return Payload::string($class::ROUTE);
        }

        return ProjectToolRoutes::nameOf($class);
    }

    /**
     * @return array<string, string> route name => why it is never a tool
     */
    public function excludedRoutes(): array
    {
        return $this->excluded;
    }
}
