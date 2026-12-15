<?php

namespace PanelAlpha\AiConsole\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * `panel_project_status`: what the panel knows of one of the user's projects
 * – its row (`pending` while the Engine creates it) and the WordPress install
 * the panel runs after the create task, which is no Engine task.
 */
final class ProjectStatus extends PanelTool
{
    public function name(): string
    {
        return self::PREFIX.'project_status';
    }

    public function description(): string
    {
        return 'Read the panel\'s state of one of your projects by its project_id (from a panel create tool): its name, '
            .'domain, status and, for a WordPress site, the install the panel runs (in_progress, finished or failed, with the error).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('The project_id a panel create tool answered.')->required(),
        ];
    }

    protected function run(Request $request): array
    {
        $params = $request->validate(['project_id' => ['required', 'integer']]);
        $application = app(ApplicationRepository::class)->findForUser($this->user, Payload::int($params['project_id'] ?? null) ?? 0);
        $install = $application->wordpressInstall;

        return [
            'project' => PanelProjects::project($application),
            'wordpress' => $install === null ? null : ['status' => $install->status, 'error' => $install->error],
        ];
    }
}
