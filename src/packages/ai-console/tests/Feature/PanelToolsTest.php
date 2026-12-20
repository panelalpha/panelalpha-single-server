<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Agents\ConversationTitleAgent;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request as ToolRequest;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Support\ToolGrants;
use PanelAlpha\AiConsole\Tools\CreateEmptyProject;
use PanelAlpha\AiConsole\Tools\CreateGitProject;
use PanelAlpha\AiConsole\Tools\CreateWordPressProject;
use PanelAlpha\AiConsole\Tools\PanelProjects;
use PanelAlpha\AiConsole\Tools\PanelTool;
use PanelAlpha\AiConsole\Tools\ProjectStatus;
use PanelAlpha\AiConsole\Tools\ServicesList;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Jobs\Application\WatchDeployJob;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\OnboardingGate;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\SimpleServiceOnboarding;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The AI Console's own tools: creating projects through the Client Area's
 * own create services as the conversation's user. The git create sends the
 * Engine the body the Client Area's create sends, and a refusal is a tool
 * answer the model reads, not a failed turn.
 *
 * The Engine is faked: `system/info`, the repository refs and the queued
 * create.
 */
final class PanelToolsTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    private const REPO = 'https://github.com/acme/crm';

    /** The fake Engine: the usernames its creates answer, in turn. */
    private object $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        $this->configureConsole();
        $this->spyBroadcasts();
        Queue::fake();
        Http::preventStrayRequests();
        ConversationTitleAgent::fake(['New project']);
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(40)], 'git.internal.example' => [TestNetwork::private(7)]]);

        $this->engine = new class
        {
            /** @var list<string> */
            public array $usernames = ['crm', 'crm2'];

            public bool $privateRepository = false;
        };
        $this->fakeEngine();
    }

    public function test_the_services_list_names_the_users_service_and_what_its_creates_need(): void
    {
        $user = User::factory()->create();

        $answer = $this->answer(new ServicesList($user));

        $this->assertSame([[
            'service_id' => VirtualService::ID,
            'name' => VirtualService::PLAN_NAME,
            'status' => 'active',
            'is_trial' => false,
            'project_limit' => null,
            'project_count' => 0,
            'may_create_projects' => true,
            'project_types' => [ServiceOnboarding::TYPE_WORDPRESS, ServiceOnboarding::TYPE_GIT, ServiceOnboarding::TYPE_FILES],
            'wordpress' => ['domain_required' => true, 'site_name_required' => false, 'free_subdomain_bases' => ['sites.example.net']],
        ]], $answer['services']);
    }

    public function test_the_git_create_runs_the_client_area_create_as_the_user_and_answers_the_task(): void
    {
        $user = User::factory()->create();

        // A user id in the arguments is not read: the tool runs as its user.
        $answer = $this->answer(new CreateGitProject($user), ['repo_url' => self::REPO, 'branch' => 'main', 'env_vars' => ['APP_NAME' => 'CRM'], 'user_id' => 999]);

        $this->assertArrayNotHasKey('error', $answer);
        $this->assertSame(501, $answer['task_id']);
        $this->assertSame(VirtualService::ID, $answer['service_id']);
        $this->assertSame('crm', $answer['project']['name']);
        $this->assertSame('crm.sites.example.net', $answer['project']['domain']);
        $this->assertSame('pending', $answer['project']['status']);
        $this->assertStringContainsString('Follow task 501 with mcp_tools_task_get', $answer['next']);

        // The wizard's repository test first, then one create with the repository.
        $this->assertSame([['repository' => self::REPO]], $this->sent('POST', 'source/refs'));
        $this->assertSame([[
            'git_repo' => self::REPO,
            'git_branch' => 'main',
            'template' => 'dind',
            'env_vars' => ['APP_NAME' => 'CRM'],
        ]], $this->sent('POST', 'projects'));
        $application = Application::query()->where('engine_username', 'crm')->firstOrFail();
        $this->assertNotNull($application->panel_created_at);
        Queue::assertPushed(WatchDeployJob::class);
    }

    public function test_the_git_create_sends_the_engine_the_client_areas_create_body(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        $this->actingAs($user)->postJson('/api/projects/deploy', [
            'service_id' => VirtualService::ID,
            'shared_access' => [],
            'source_type' => 'git',
            'repo_url' => self::REPO,
            'token' => null,
            'branch' => 'main',
            'env_vars' => ['APP_NAME' => 'CRM'],
        ])->assertOk();

        $this->answer(new CreateGitProject($user), ['repo_url' => self::REPO, 'branch' => 'main', 'env_vars' => ['APP_NAME' => 'CRM']]);

        [$byClientArea, $byTool] = $this->sent('POST', 'projects');
        $this->assertSame($byClientArea, $byTool);
    }

    public function test_ssh_private_and_internal_repositories_create_nothing(): void
    {
        $user = User::factory()->create();
        $tool = new CreateGitProject($user);

        $ssh = $this->answer($tool, ['repo_url' => 'git@github.com:acme/crm.git']);
        $this->assertSame(CreateGitProject::PRIVATE_REPOSITORIES, $ssh['hint']);

        // The repository test answers the wizard's sentence for a repository that asks for credentials.
        $this->engine->privateRepository = true;
        $private = $this->answer($tool, ['repo_url' => self::REPO]);
        $this->assertSame(\PanelAlpha\ClientArea\Projects\GitService::TOKEN_REPOSITORY_NOT_FOUND_MESSAGE, $private['error']);
        $this->assertSame(CreateGitProject::PRIVATE_REPOSITORIES, $private['hint']);

        // The panel's host guard, as for the wizard's test: an internal address is never cloned.
        $internal = $this->answer($tool, ['repo_url' => 'https://git.internal.example/acme/crm']);
        $this->assertArrayHasKey('error', $internal);

        $this->assertSame([], $this->sent('POST', 'projects'));
    }

    public function test_the_wordpress_create_runs_the_domain_step_and_the_install(): void
    {
        $user = User::factory()->create();
        $this->engine->usernames = ['myblog'];

        $answer = $this->answer(new CreateWordPressProject($user), ['domain' => 'myblog.sites.example.net', 'site_name' => 'My Blog']);

        $this->assertArrayNotHasKey('error', $answer);
        $this->assertSame(501, $answer['task_id']);
        $this->assertSame('myblog', $answer['project']['name']);
        $this->assertSame(['status' => WordPressInstall::IN_PROGRESS], $answer['wordpress']);
        $this->assertStringContainsString('panel_project_status', $answer['next']);

        // The domain step's classic project on the domain, then the queued install.
        $this->assertSame([['domain' => 'myblog.sites.example.net']], $this->sent('POST', 'projects'));
        $application = Application::query()->where('engine_username', 'myblog')->firstOrFail();
        $this->assertNotNull($application->onboarding_at);
        $install = WordPressInstall::query()->where('application_id', $application->id)->firstOrFail();
        $this->assertSame('My Blog', $install->params['title'] ?? null);
        $this->assertSame($user->email, $install->params['admin_email'] ?? null);
        Queue::assertPushed(InstallWordPressJob::class);

        // The panel's state of the install, for the agent to follow.
        $status = $this->answer(new ProjectStatus($user), ['project_id' => $application->id]);
        $this->assertSame(['status' => WordPressInstall::IN_PROGRESS, 'error' => null], $status['wordpress']);
        $this->assertSame(['error' => PanelTool::NOT_FOUND], $this->answer(new ProjectStatus($user), ['project_id' => $application->id + 100]));
    }

    public function test_the_wordpress_create_checks_its_arguments_before_it_creates_anything(): void
    {
        $user = User::factory()->create();
        $tool = new CreateWordPressProject($user);

        // Community's domain step asks for a domain.
        $this->assertSame("The domain field is required: this service does not generate one.", $this->answer($tool, ['site_name' => 'My Blog'])['error']);
        // The install request's own rules, before the domain step.
        $this->assertArrayHasKey('admin_email', $this->answer($tool, ['domain' => 'myblog.sites.example.net', 'admin_email' => 'not-an-email'])['errors']);

        $this->assertSame([], $this->sent('POST', 'projects'));
    }

    public function test_the_empty_create_makes_the_files_steps_container_project_without_waiting_for_an_upload(): void
    {
        $user = User::factory()->create();

        $answer = $this->answer(new CreateEmptyProject($user), ['name' => 'My CRM']);

        $this->assertSame(501, $answer['task_id']);
        $this->assertSame('crm', $answer['project']['name']);
        $this->assertStringContainsString('project_rebuild', $answer['next']);
        // The files step's create: a container project named like the Engine names it.
        $this->assertSame([['template' => 'dind', 'name' => 'mycrm']], $this->sent('POST', 'projects'));
        $application = Application::query()->where('engine_username', 'crm')->firstOrFail();
        $this->assertNull($application->onboarding_files_at);
        $this->assertSame([], $this->sent('GET', 'tasks/501'));
    }

    public function test_a_demo_panel_makes_no_project_and_says_so(): void
    {
        config(['client-area.demo_mode' => true]);
        $user = User::factory()->create();

        foreach ([new CreateGitProject($user), new CreateEmptyProject($user), new CreateWordPressProject($user)] as $tool) {
            $answer = $this->answer($tool, ['repo_url' => self::REPO, 'name' => 'My CRM', 'domain' => 'myblog.sites.example.net', 'admin_email' => 'admin@example.com']);
            $this->assertSame(DemoMode::message(), $answer['error'] ?? null, $tool->name());
        }

        $this->assertSame([], $this->sent('POST', 'projects'));
        $this->assertSame(0, Application::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_another_users_service_is_refused_and_several_services_need_a_choice(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->bindServices([$alice->id => [1, 3], $bob->id => [2]]);

        foreach ([new CreateGitProject($alice), new CreateEmptyProject($alice), new CreateWordPressProject($alice)] as $tool) {
            $answer = $this->answer($tool, ['repo_url' => self::REPO, 'domain' => 'myblog.sites.example.net', 'service_id' => 2]);
            $this->assertSame(PanelProjects::NOT_YOUR_SERVICE, $answer['error'], $tool->name());

            $answer = $this->answer($tool, ['repo_url' => self::REPO, 'domain' => 'myblog.sites.example.net']);
            $this->assertSame(PanelProjects::SEVERAL_SERVICES, $answer['error'], $tool->name());
        }

        // Bob's own service is his.
        $this->assertSame([2], array_column($this->answer(new ServicesList($bob))['services'], 'service_id'));
        $this->assertSame([], $this->sent('POST', 'projects'));
    }

    public function test_a_plan_refusal_is_a_tool_answer_the_model_reads_and_the_turn_goes_on(): void
    {
        $this->refuseProjectTypes();
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('task_get')]);
        ConsoleAgent::fake([
            new ToolCall('call_1', 'panel_project_create_git', ['repo_url' => self::REPO, 'service_id' => VirtualService::ID]),
            'Your plan does not allow Git projects.',
        ]);
        $state = app(Conversations::class)->create($user);

        app(Conversations::class)->send($user, $state, 'Deploy some kind of CRM app for me');
        $this->runQueuedTurn();

        $state->refresh();
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->status);
        $this->assertSame('completed', $this->consoleEvents($state->id, 'turn_finished')[0]['status'] ?? null);
        $steps = (string) DB::table('agent_conversation_messages')->where('conversation_id', $state->id)->where('role', 'assistant')->value('steps');
        $this->assertStringContainsString(OnboardingGate::TYPE_NOT_ALLOWED, $steps);
        $this->assertSame([], $this->sent('POST', 'projects'));

        // The agent got the console's tools beside the MCP tools, and is told to create projects with them.
        ConsoleAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $names = array_map(static fn ($tool): string => method_exists($tool, 'name') ? $tool->name() : '', [...$prompt->agent->tools()]);
            $instructions = (string) $prompt->agent->instructions();

            return in_array('mcp_tools_task_get', $names, true)
                && array_diff(['panel_services_list', 'panel_project_create_git', 'panel_project_create_empty', 'panel_project_create_wordpress', 'panel_project_status'], $names) === []
                && str_contains($instructions, 'use these, not the MCP `service_domain_create` or `project_deploy`')
                && str_contains($instructions, '`panel_project_create_git`')
                && str_contains($instructions, 'build-from-scratch');
        });
    }

    public function test_creates_follow_the_approval_mode_and_the_conversations_grants(): void
    {
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $create = new CreateGitProject($user, new ToolGrants($state->id));
        $list = new ServicesList($user, new ToolGrants($state->id));
        $request = new ToolRequest(['repo_url' => self::REPO]);

        // Creating is a change, not a destruction.
        config(['ai-console.approvals.mode' => 'destructive']);
        $this->assertNull($create->shouldRequestApproval($request));

        // `always` asks for every call, as for the Engine tools, until the user allows the tool for the chat.
        config(['ai-console.approvals.mode' => 'always']);
        $this->assertNotNull($create->shouldRequestApproval($request));
        $this->assertNotNull($list->shouldRequestApproval($request));
        $state->forceFill(['allowed_tools' => ['panel_project_create_git']])->save();
        $this->assertNull($create->shouldRequestApproval($request));
        $this->assertNotNull($list->shouldRequestApproval($request));

        config(['ai-console.approvals.mode' => 'never']);
        $this->assertNull($list->shouldRequestApproval($request));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function answer(PanelTool $tool, array $arguments = []): array
    {
        $answer = json_decode($tool->handle(new ToolRequest($arguments)), true);
        $this->assertIsArray($answer);

        return $answer;
    }

    /**
     * The bodies the fake Engine received for one route.
     *
     * @return list<array<string, mixed>>
     */
    private function sent(string $method, string $path): array
    {
        return array_values(Http::recorded(static fn (Request $request): bool => $request->method() === $method
            && parse_url($request->url(), PHP_URL_PATH) === '/api/'.$path)
            ->map(static fn (array $pair): array => $pair[0]->data())
            ->all());
    }

    /**
     * A paid edition's services: each user has their own.
     *
     * @param  array<int, list<int>>  $owned  user id => service ids
     */
    private function bindServices(array $owned): void
    {
        $this->app->instance(ServiceDirectory::class, new class($owned) implements ServiceDirectory
        {
            /** @param  array<int, list<int>>  $owned */
            public function __construct(private readonly array $owned) {}

            public function forUser(Authenticatable $user): array
            {
                return array_map(static fn (int $id): HostingService => new HostingService($id, 'Plan '.$id), $this->owned[(int) $user->getAuthIdentifier()] ?? []);
            }

            public function findForUser(Authenticatable $user, int $id): ?HostingService
            {
                return in_array($id, $this->owned[(int) $user->getAuthIdentifier()] ?? [], true) ? new HostingService($id, 'Plan '.$id) : null;
            }

            public function ofApplication(Application $application): HostingService
            {
                return new HostingService(1, 'Plan 1');
            }

            public function applicationsOf(HostingService $service, array $applications): array
            {
                return $applications;
            }
        });
    }

    /** A plan that allows no project type; every other answer is Community's. */
    private function refuseProjectTypes(): void
    {
        $this->app->instance(ServiceOnboarding::class, new class implements ServiceOnboarding
        {
            private SimpleServiceOnboarding $community;

            public function __construct()
            {
                $this->community = new SimpleServiceOnboarding;
            }

            public function mode(HostingService $service): string
            {
                return $this->community->mode($service);
            }

            public function homeFields(HostingService $service): array
            {
                return $this->community->homeFields($service);
            }

            public function blockedThemes(HostingService $service): array
            {
                return [];
            }

            public function generatedDomain(HostingService $service, ?string $siteName): ?string
            {
                return null;
            }

            public function allowsDomain(HostingService $service, string $domain): bool
            {
                return true;
            }

            public function siteName(HostingService $service, ?string $name, array $taken): ?string
            {
                return $name;
            }

            public function allowsProjectType(HostingService $service, string $type): bool
            {
                return false;
            }

            public function hasExternalWordPressBuilder(HostingService $service): bool
            {
                return $this->community->hasExternalWordPressBuilder($service);
            }
        });
    }

    private function fakeEngine(): void
    {
        $engine = $this->engine;

        Http::fake([
            // Engine: core/app/Http/Controllers/SystemController.php:52 -> info(), {data:{…, sites_base_domain}}
            'engine.example.com/api/system/info' => Http::response(['data' => ['sites_base_domain' => 'sites.example.net']]),
            'engine.example.com/api/source/refs' => static fn () => $engine->privateRepository
                // Engine: core/app/Http/Controllers/SourceRefsController.php:112 -> refsFailure(), problem authentication_failed
                ? Http::response(['message' => 'Authentication failed.', 'errors' => ['git_token' => ['Authentication failed.']], 'problems' => [['field' => 'git_token', 'code' => 'authentication_failed', 'message' => 'Authentication failed.']]], 422)
                // Engine: core/app/Http/Controllers/SourceRefsController.php:80 -> refs(), {data:{repository, default_branch, branches, tags, truncated}}
                : Http::response(['data' => ['repository' => self::REPO, 'default_branch' => 'main', 'branches' => ['main'], 'tags' => [], 'truncated' => false]]),
            'engine.example.com/api/projects' => static function () use ($engine) {
                $username = array_shift($engine->usernames) ?? 'app';

                // Engine: core/app/Http/Controllers/UserController.php:218 -> storeAsync(), 202 AcceptedTask (TaskResource + inspection)
                return Http::response(['data' => [
                    'id' => 501, 'username' => $username, 'status' => 'queued',
                    'details' => ['username' => $username, 'domain' => $username.'.sites.example.net', 'action' => 'deploy'],
                    'inspection' => null,
                ]], 202);
            },
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:61 -> index(), {data:[…]}: no deploy yet
            'engine.example.com/api/projects/*/deploys' => Http::response(['data' => []]),
            'engine.example.com/api/projects/all*' => static function () use ($engine) {
                $projects = [];
                foreach (Application::query()->get() as $application) {
                    $projects[] = ['id' => $application->id, 'username' => $application->engine_username, 'domain' => $application->domain, 'status' => 'active', 'details' => [], 'created_at' => '2026-11-25T00:00:00+00:00'];
                }

                // Engine: core/app/Http/Controllers/UserController.php:136 -> listAll(), UserCollection
                return Http::response(['data' => $projects]);
            },
        ]);
    }

    /**
     * Run the newest queued `BroadcastAgent` the way the worker does: after a
     * trip through serialisation, `failed()` on an exception.
     */
    private function runQueuedTurn(): void
    {
        $job = Queue::pushed(ConsoleTurnJob::class)->last();
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);
        $job = unserialize(serialize($job));
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);

        try {
            $job->handle();
        } catch (\Throwable $e) {
            $job->failed($e);
        }
    }
}
