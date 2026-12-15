<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `cron_job_update`: one of a project's cron jobs, replaced as the Client
 * Area's Cron Jobs page edits it.
 */
final class CronJobUpdateTool extends RouteTool
{
    public const string NAME = 'cron_job_update';

    public const string ROUTE = 'client-area.hosting.cron.update';

    public const string TOOLSET = 'cronjobs';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a cron job',
            'description' => 'Replace one of a project\'s cron jobs: its command and all five schedule fields.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'hash' => ['type' => 'string', 'description' => 'The job\'s `hash`, as cron_job_list answers it.'],
                    'command' => ['type' => 'string', 'description' => 'The command to run, on one line.'],
                    'minute' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron minute field, for example `*/5`.'],
                    'hour' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron hour field.'],
                    'day_of_month' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron day-of-month field.'],
                    'month' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron month field.'],
                    'day_of_week' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Cron day-of-week field.'],
                    'service' => ['type' => 'string', 'maxLength' => 63, 'description' => 'On a container project: the Compose service the job runs in. Leave it out on PHP hosting.'],
                ],
                'required' => ['name', 'hash', 'command', 'minute', 'hour', 'day_of_month', 'month', 'day_of_week'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
