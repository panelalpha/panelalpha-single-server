<?php

namespace PanelAlpha\AiConsole\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

/**
 * `panel_services_list`: the user's hosting services and what each lets the
 * create tools make (the `/home` service keys the Client Area's wizard reads).
 */
final class ServicesList extends PanelTool
{
    public function name(): string
    {
        return self::PREFIX.'services_list';
    }

    public function description(): string
    {
        return 'List your hosting services (plans) in the panel: service_id, name, the project types each allows '
            .'(wordpress; git: from a repository; files: an empty container project to build in), the project limit '
            .'and count, and what a WordPress site needs (whether a domain is required, and the bases a free subdomain '
            .'can use, e.g. "myblog.<base>"). Call it before a panel_project_create_* tool when unsure which service to use.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request): array
    {
        return ['services' => app(PanelProjects::class)->describeServices($this->user)];
    }
}
