<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\Settings\PanelEditionSwitch;
use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `panel_edition_switch`: the panel's image switched to a paid edition by its
 * Engine.
 */
final class PanelEditionSwitchTool extends RouteTool
{
    public const string NAME = 'panel_edition_switch';

    public const string ROUTE = 'community.panel_edition.update';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Switch the panel\'s edition',
            'description' => 'Switch this panel to a paid edition. The Engine restarts the panel into the new image within a few minutes and keeps its data; without a paid licence the panel then asks for one. Follow the switch with panel_edition_get.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'edition' => ['type' => 'string', 'enum' => PanelEditionSwitch::TARGETS, 'description' => 'The edition to switch to.'],
                ],
                'required' => ['edition'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
