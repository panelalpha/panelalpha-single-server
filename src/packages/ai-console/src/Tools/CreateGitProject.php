<?php

namespace PanelAlpha\AiConsole\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Tools\Request;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Git\RepositoryUrl;
use PanelAlpha\ClientArea\Http\Requests\Project\ProjectDeployRequest;
use PanelAlpha\ClientArea\Projects\OnboardingDeployService;
use PanelAlpha\ClientArea\Projects\OnboardingService;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * `panel_project_create_git`: the Client Area wizard's "Deploy from Git" for a
 * public repository – the repository test the wizard runs first
 * (`OnboardingService::testGitUrl`), then `POST /projects/deploy` with
 * `source_type: git` and no domain step (`OnboardingController::deploy`,
 * `OnboardingDeployService`): the container project is created with the
 * repository in one Engine create, and its create task is answered for the
 * agent to follow.
 *
 * Private repositories are not taken: a token would have to pass through the
 * model, and the deploy key needs the user on the forge. The answer sends the
 * user to the wizard (token or "Generate key"); the agent works on the
 * project once it exists.
 */
final class CreateGitProject extends PanelTool
{
    public const string PRIVATE_REPOSITORIES = 'Private repositories are not deployed from the AI Console: the user creates the project in the panel '
        .'(Add New > Deploy from Git, with an access token or a deploy key), then you can work on it.';

    public function name(): string
    {
        return self::PREFIX.'project_create_git';
    }

    public function description(): string
    {
        return 'Create a new container project in the panel from a public Git repository (https URL) and start '
            .'its deploy, as the panel\'s Add New > Deploy from Git does. The Engine names the project and gives it '
            .'a free address. Answers the project and the Engine task id: follow it with mcp_tools_task_get. '
            .'Private repositories are not supported here.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'repo_url' => $schema->string()->description('The public repository URL, e.g. https://github.com/owner/repo.')->required(),
            'branch' => $schema->string()->description('The branch to deploy. Omit for the repository\'s default branch.'),
            'env_vars' => $schema->object()->description('Environment variables for the app, name => value (strings).'),
            'service_id' => $schema->integer()->description('The hosting service (panel_services_list). Omit when you have only one that allows Git projects.'),
        ];
    }

    protected function run(Request $request): array
    {
        // `POST /projects/deploy`'s own rules, for the body the wizard sends.
        $rules = (new ProjectDeployRequest)->rules();
        $rules['service_id'] = ['nullable', 'integer'];
        $rules['repo_url'] = ['required', 'string', 'max:2048'];
        $params = Validator::validate(['source_type' => 'git'] + $request->all(['repo_url', 'branch', 'env_vars', 'service_id']), $rules);
        $repoUrl = trim(Payload::string($params['repo_url'] ?? ''));

        $parsed = RepositoryUrl::parse($repoUrl);
        if ($parsed !== null && RepositoryUrl::isSsh($parsed['canonical'])) {
            return ['error' => 'An SSH repository address needs a deploy key.', 'hint' => self::PRIVATE_REPOSITORIES];
        }

        $projects = app(PanelProjects::class);
        $service = $projects->serviceFor($this->user, Payload::int($params['service_id'] ?? null), ServiceOnboarding::TYPE_GIT);

        // The wizard tests the address before it deploys (`git-deploy.ts`
        // `connectGitRepo`), so a wrong or private repository creates nothing.
        $test = app(OnboardingService::class)->testGitUrl($repoUrl);
        if (! $test['success']) {
            return ['error' => $test['error_message'] ?? 'Could not read the repository.', 'hint' => self::PRIVATE_REPOSITORIES];
        }

        $started = app(OnboardingDeployService::class)->startFromGit($this->user, [
            'service_id' => $service->id,
            'source_type' => 'git',
            'repo_url' => $repoUrl,
            'branch' => $params['branch'] ?? null,
            'env_vars' => $params['env_vars'] ?? null,
        ]);

        $next = $started->taskId !== null
            ? "Follow task {$started->taskId} with mcp_tools_task_get until it is completed, failed or cancelled, telling the user it runs. "
                .'Then check that the app answers and report its address.'
            : 'The panel follows the deploy; read the project with your MCP tools.';

        return [
            'project' => PanelProjects::project($started->application),
            'service_id' => $service->id,
            'task_id' => $started->taskId,
            'next' => $next,
        ];
    }
}
