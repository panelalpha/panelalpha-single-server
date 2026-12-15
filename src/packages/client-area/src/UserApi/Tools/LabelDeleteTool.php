<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `label_delete`: a label, deleted from the user and every project.
 */
final class LabelDeleteTool extends RouteTool
{
    public const string NAME = 'label_delete';

    public const string ROUTE = 'client-area.labels.destroy';

    public const string TOOLSET = 'labels';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a label',
            'description' => 'Delete one of your labels; it comes off every project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The label\'s title.'],
                ],
                'required' => ['title'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
