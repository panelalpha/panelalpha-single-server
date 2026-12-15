<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * `service_list`: the user's services, as the Client Area's services answer
 * them, each cut to what a caller needs to create a project on one.
 */
final class ServiceListTool extends RouteTool
{
    public const string NAME = 'service_list';

    public const string ROUTE = 'client-area.hosting.services.index';

    public const string TOOLSET = 'services';

    public const string SCOPE = self::ACCOUNT;

    public const string SUMMARY = 'List the services you can create a project on';

    public const bool LISTED = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List your services',
            'description' => 'List your services: `id` (pass it as `service_id` to service_domain_create and project_deploy), plan, status, trial, `project_limit` (null: unlimited), the `projects` on it and `server_id`, the server its projects are made on (null on a panel with one server).',
            'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
            'annotations' => self::annotations(),
        ];
    }

    protected static function output(array $data): array
    {
        $services = [];
        foreach (Payload::objects($data['data'] ?? null) as $service) {
            $limit = Payload::int(Payload::object($service['plan_settings'] ?? null)['instance_limit'] ?? null);
            $services[] = [
                'id' => $service['id'] ?? null,
                'plan' => $service['plan_name'] ?? null,
                'status' => $service['status'] ?? null,
                'server_id' => $service['server_id'] ?? null,
                'owned' => $service['owned'] ?? null,
                'is_trial' => $service['is_trial'] ?? null,
                'trial_expiry_at' => $service['trial_expiry_at'] ?? null,
                // The page reads no limit as the largest integer.
                'project_limit' => $limit === PHP_INT_MAX ? null : $limit,
                'projects' => count(array_filter(
                    Payload::objects($service['instances'] ?? null),
                    static fn (array $instance): bool => ($instance['parent_id'] ?? null) === null,
                )),
            ];
        }

        return ['data' => $services];
    }
}
