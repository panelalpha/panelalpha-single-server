<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;

/**
 * The project tools only the Free edition offers: a project's overlay and a
 * backup restored into a new project. The Free owner runs the server; in a
 * paid edition these are the server administrator's, in the Admin Area, and a
 * key's call is refused ({@see McpToolCatalogue::ENGINE_REFUSED}).
 */
final class FreeProjectMcpTools
{
    /** @var list<class-string<McpTool>> */
    public const array TOOLS = [
        ProjectOverlayGetTool::class,
        ProjectOverlaySetTool::class,
        ProjectOverlayDeleteTool::class,
        BackupRestoreIntoTool::class,
    ];
}
