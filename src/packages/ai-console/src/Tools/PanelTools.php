<?php

namespace PanelAlpha\AiConsole\Tools;

use PanelAlpha\AiConsole\Support\ToolGrants;
use PanelAlpha\ClientArea\Contracts\PanelUser;

/**
 * The console's own tools the agent gets beside the panel's MCP tools, for
 * the conversation's user: creating projects as the Client Area's wizard does
 * (a WordPress install, a deploy from Git, an empty project to build in), and
 * a screenshot of a site through the panel's thumbnail capture.
 */
final class PanelTools
{
    /**
     * @return list<PanelTool>
     */
    public static function for(PanelUser $user, ?ToolGrants $grants = null): array
    {
        return [
            new ServicesList($user, $grants),
            new CreateGitProject($user, $grants),
            new CreateEmptyProject($user, $grants),
            new CreateWordPressProject($user, $grants),
            new ProjectStatus($user, $grants),
            new SitePreview($user, $grants),
        ];
    }
}
