<?php

namespace PanelAlpha\ClientArea\Services;

/**
 * A hosting service as the Client Area shows it (old `User\ServiceResource`):
 * the subscription a user's projects belong to. Community has exactly one, the
 * virtual service ({@see \PanelAlpha\ClientArea\Support\VirtualService});
 * a paid edition has one per user and plan.
 */
final readonly class HostingService
{
    /**
     * @param  int|null  $projectLimit  null = unlimited
     * @param  list<string>|null  $allowedPhpVersions
     */
    public function __construct(
        public int $id,
        public string $planName,
        public string $status = 'active',
        public ?int $projectLimit = null,
        public bool $isTrial = false,
        public ?string $trialExpiresAt = null,
        public bool $owned = true,
        // Whether the project's user may change its automatic backups; a plan
        // that sets them for its projects says no (Pro `BackupSchedules`).
        public bool $automaticBackupsEditable = true,
        // The plan's upgrade link (old `Service::getUpgradeUrl()`): `""` without one; null in Community, which has no plans.
        public ?string $upgradeLink = null,
        // The plan's WordPress MCP switch and client config template (old
        // `config.developer_tools.wordpress_mcp_enabled` / `wordpress_mcp_config_template`,
        // `Plan::getWordpressMcpConfigTemplate()`): off, as a new old plan was,
        // and no template, in Community, which has no plans.
        public bool $wordpressMcpEnabled = false,
        public string $wordpressMcpConfigTemplate = '',
        // The plan's project rules the Client Area reads from the project's
        // `plan_settings` (old `InstanceResource`): whether the "Copy project"
        // entries show (`other.allow_copy_instances_to_other_plans`, hidden
        // when the plan leaves it unset), the domain a staging copy takes
        // (`subdomains.domain_for_staging_type` / `fixed_domain_for_staging`)
        // and the "Set your domain" DNS check before the change
        // (`dns.enabled_eager_dns_verification`). Without a plan: the defaults
        // below.
        public bool $copyAllowed = true,
        public string $stagingDomainType = 'subdomain_of_site_domain',
        public string $stagingFixedDomain = '',
        public bool $eagerDomainDnsVerification = false,
        // The PHP versions a project's user may pick (old
        // `Plan::userAvailablePhpVersions()`: the plan's list when it allows the
        // change, else none); null without a plan, where every version the
        // Engine has is offered and taken.
        public ?array $allowedPhpVersions = null,
        // Whether the owner may create a new project of this service from a
        // backup of one of their projects (the plan's
        // `backups.allow_create_instance_from_backup`, off unless the plan
        // turns it on). Without a plan the owner runs the server, so it is on.
        public bool $createFromBackupAllowed = true,
        // Whether a deleted project's completed backups are kept, for an
        // administrator to restore or delete (the plan's
        // `backups.keep_backups_on_delete`, off unless the plan turns it on;
        // independent of `createFromBackupAllowed`). Without a plan it is on;
        // Community keeps none all the same, it has no administrator
        // ({@see \PanelAlpha\ClientArea\Projects\KeptBackups::keeperOf()}).
        public bool $keepBackupsOnDelete = true,
        // The service owner's user id; null in Community, whose one user owns
        // every project, and for a project of no service.
        public ?int $userId = null,
        // The server (Engine) the service's projects are made on; null in
        // Community, which has one. The Client Area reads it to tell a backup
        // or a copy that goes onto another server than its project's.
        public ?int $serverId = null,
        // Whether the plan lets a project's user switch its SFTP accounts to
        // SSH and back, and whether new projects start with SSH (old
        // `Plan::sshAccessAllowed()` / `sshAccessEnabledByDefault()`).
        public bool $sshAccessAllowed = false,
        public bool $sshAccessByDefault = false,
    ) {}

    /**
     * The plan's SSH switches as the Client Area reads them, both off on a
     * server that cannot change the access type.
     *
     * @return array{allow_user_enable_ssh_access: bool, default_ssh_access_enabled: bool}
     */
    public function sshAccessSettings(bool $changeable): array
    {
        return [
            'allow_user_enable_ssh_access' => $changeable && $this->sshAccessAllowed,
            'default_ssh_access_enabled' => $changeable && $this->sshAccessByDefault,
        ];
    }
}
