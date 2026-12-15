<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `label_create`: a label to sort projects with.
 */
final class LabelCreateTool extends RouteTool
{
    public const string NAME = 'label_create';

    public const string ROUTE = 'client-area.labels.store';

    public const string TOOLSET = 'labels';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add a label',
            'description' => 'Add a label to sort your projects with.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The label\'s title.'],
                    'color' => ['type' => 'string', 'pattern' => '^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$', 'description' => 'Its colour, as `#rrggbb`.'],
                ],
                'required' => ['title', 'color'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
