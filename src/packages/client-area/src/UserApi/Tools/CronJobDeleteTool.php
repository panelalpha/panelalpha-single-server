<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `cron_job_delete`: one of a project's cron jobs, removed as the Client
 * Area's Cron Jobs page removes it.
 */
final class CronJobDeleteTool extends RouteTool
{
    public const string NAME = 'cron_job_delete';

    public const string ROUTE = 'client-area.hosting.cron.destroy';

    public const string TOOLSET = 'cronjobs';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete a cron job',
            'description' => 'Delete one of a project\'s cron jobs.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'hash' => ['type' => 'string', 'description' => 'The job\'s `hash`, as cron_job_list answers it.'],
                ],
                'required' => ['name', 'hash'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
