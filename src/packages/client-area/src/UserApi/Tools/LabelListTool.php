<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `label_list`: the labels the user sorts projects with.
 */
final class LabelListTool extends RouteTool
{
    public const string NAME = 'label_list';

    public const string ROUTE = 'client-area.labels.index';

    public const string TOOLSET = 'labels';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List your labels',
            'description' => 'List the labels you sort your projects with.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
