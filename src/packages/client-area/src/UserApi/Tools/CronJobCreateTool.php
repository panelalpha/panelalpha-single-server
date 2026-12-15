<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `cron_job_create`: a cron job on a project, as the Client Area's Cron Jobs
 * page adds one.
 */
final class CronJobCreateTool extends RouteTool
{
    public const string NAME = 'cron_job_create';

    public const string ROUTE = 'client-area.hosting.cron.store';

    public const string TOOLSET = 'cronjobs';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add a cron job',
            'description' => 'Add a cron job to a project: the command and its five cron schedule fields.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'command' => ['type' => 'string', 'description' => 'The command to run, on one line.'],
                    'minute' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron minute field, for example `*/5`.'],
                    'hour' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron hour field.'],
                    'day_of_month' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron day-of-month field.'],
                    'month' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron month field.'],
                    'day_of_week' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron day-of-week field.'],
                    'service' => ['type' => 'string', 'maxLength' => 63, 'description' => 'On a container project: the Compose service the job runs in. Leave it out on PHP hosting.'],
                ],
                'required' => ['name', 'command', 'minute', 'hour', 'day_of_month', 'month', 'day_of_week'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
