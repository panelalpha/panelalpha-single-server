<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * `deploy_log_live`: the deploy running on a project and its log so far.
 */
final class DeployLogLiveTool extends RouteTool
{
    public const string NAME = 'deploy_log_live';

    public const string ROUTE = 'client-area.projects.deploy_logs.live';

    public const string TOOLSET = 'deploy-log';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Follow a running deploy',
            'description' => 'Read the deploy running on a project and its log from `offset`; both are null when nothing runs.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The log lines already read: the offset the previous answer gave.'],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }

    /** The route reads any offset it does not understand as 0, as the page sends none; a caller is told instead. */
    protected static function input(array $fields): array
    {
        $properties = Payload::object(Payload::object(self::definition()['inputSchema'] ?? null)['properties'] ?? null);

        return ToolArguments::checked(['properties' => $properties], Payload::object($fields), self::NAME);
    }
}
