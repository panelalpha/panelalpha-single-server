<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;

/**
 * The Free owner's server management as MCP tools: the panel's settings and
 * address, the sites' base domain, the backup schedule and storage, the
 * backup key (its state, enabling, rotating and synchronising it; never the
 * key itself), the server's tasks, the upgrade link and the switch to a
 * paid edition. Only the Free edition has these routes, so it adds these
 * tools to the panel's catalogue ({@see McpToolCatalogue::register()}).
 */
final class ServerMcpTools
{
    /** @var list<class-string<McpTool>> */
    public const array TOOLS = [
        ServerSettingsGetTool::class,
        ServerSettingsSetTool::class,
        ServerUrlSetTool::class,
        ServerSitesBaseDomainGetTool::class,
        ServerSitesBaseDomainSetTool::class,
        ServerBackupSettingsGetTool::class,
        ServerBackupSettingsSetTool::class,
        ServerBackupStoreSetTool::class,
        ServerBackupStoreDeleteTool::class,
        ServerBackupKeyGetTool::class,
        ServerBackupKeyEnableTool::class,
        ServerBackupKeyRotateTool::class,
        ServerBackupKeySyncTool::class,
        ServerBackupKeyUsageTool::class,
        ServerTaskListTool::class,
        PanelUpgradeLinkTool::class,
        PanelEditionGetTool::class,
        PanelEditionSwitchTool::class,
    ];
}
