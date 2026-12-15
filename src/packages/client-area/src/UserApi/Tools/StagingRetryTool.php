<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `staging_retry`: a staging copy that failed, made again.
 */
final class StagingRetryTool extends RouteTool
{
    public const string NAME = 'staging_retry';

    public const string ROUTE = 'client-area.projects.staging.retry';

    public const string TOOLSET = 'staging';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const array PARAMETERS = ['stagingId' => 'staging_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Retry a staging copy',
            'description' => 'Make a staging copy that failed again.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'staging_id' => ['type' => 'string', 'description' => 'The failed staging project\'s id.'],
                    'protocol' => ['type' => 'string', 'enum' => ['https://', 'http://'], 'description' => 'The staging site\'s protocol.'],
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The domain the staging copy runs on; leave it out for the default.'],
                    'dir' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]+$', 'description' => 'A directory under that domain: letters, digits, `_` and `-`.'],
                ],
                'required' => ['name', 'staging_id'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
