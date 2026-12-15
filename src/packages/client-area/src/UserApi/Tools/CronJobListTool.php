<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `cron_job_list`: a project's cron jobs, as the Client Area's Cron Jobs page
 * lists them.
 */
final class CronJobListTool extends RouteTool
{
    public const string NAME = 'cron_job_list';

    public const string ROUTE = 'client-area.hosting.cron.index';

    public const string TOOLSET = 'cronjobs';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s cron jobs',
            'description' => 'List a project\'s cron jobs: each with its schedule, command and `hash` (pass it to cron_job_update and cron_job_delete).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
