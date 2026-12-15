<?php

namespace PanelAlpha\AiConsole\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Projects\OnboardingDomainStep;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * `panel_project_create_empty`: an empty container (DinD) project to build an
 * app in from scratch – the container project the Client Area wizard's
 * "Upload files" domain step creates (`OnboardingDomainStep::createContainer`,
 * the plan's `files` project type), without the upload: the agent writes the
 * files into `~/project` with the MCP file and shell tools and deploys
 * them with `project_rebuild`.
 */
final class CreateEmptyProject extends PanelTool
{
    public function name(): string
    {
        return self::PREFIX.'project_create_empty';
    }

    public function description(): string
    {
        return 'Create a new, empty container project in the panel to build an app in from scratch. The Engine gives '
            .'it a free address and an environment; the app\'s files go in ~/project (file_write, ssh_run) and '
            .'project_rebuild deploys them. Answers the project and the Engine task id: follow it with mcp_tools_task_get '
            .'before you write files. Load the build-from-scratch skill first.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('A short project name hint (lowercase letters and digits, e.g. "crm"). Omit to let the Engine pick one.'),
            'service_id' => $schema->integer()->description('The hosting service (panel_services_list). Omit when you have only one that allows it.'),
        ];
    }

    protected function run(Request $request): array
    {
        $params = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'service_id' => ['nullable', 'integer'],
        ]);

        $projects = app(PanelProjects::class);
        $service = $projects->serviceFor($this->user, Payload::int($params['service_id'] ?? null), ServiceOnboarding::TYPE_FILES);

        $created = app(OnboardingDomainStep::class)->createContainer($this->user, $service, Payload::nullableString($params['name'] ?? null));

        $name = $created->application->engine_username;
        $next = ($created->taskId !== null ? "Follow task {$created->taskId} with mcp_tools_task_get until it is completed (the environment is ready). " : '')
            ."Then write the app into ~/project of project {$name} (file_write with paths like project/index.html; ssh_run "
            .'starts in the home directory, so run "cd project && ..."), deploy it with project_rebuild and follow its deploy too.';

        return [
            'project' => PanelProjects::project($created->application),
            'service_id' => $service->id,
            'task_id' => $created->taskId,
            'next' => $next,
        ];
    }
}
