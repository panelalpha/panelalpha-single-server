<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Http\Controllers\Project\WordPressMcpController;
use PanelAlpha\ClientArea\Http\Middleware\ForgetAppHealthAfterWrites;
use PanelAlpha\ClientArea\Http\Middleware\RefuseInactiveServiceWrites;
use PanelAlpha\ClientArea\Jobs\WordPress\WordPressMcpJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;
use PanelAlpha\ClientArea\Projects\WordPressMcp;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The WordPress MCP page's routes (old `User\Instance\Wordpress\McpController`,
 * old routes/api.php:312-315, and the `EnableWordpressMcp` /
 * `DisableWordpressMcp` jobs), on the Engine's `wp/*` endpoints.
 *
 * Contract:
 *  - `GET /projects/{id}/wordpress/mcp` stays unprivileged and answers the
 *    old `{state, endpoint, config_json, health_check}`: `disabled` without an
 *    active `mcp-adapter` plugin, `active` when the endpoint answers,
 *    `endpoint_unavailable` when it is a 404;
 *  - POST and DELETE need `wordpress.manage_mcp` (403 before the Engine) and
 *    queue the job; the POST also needs the plan's WordPress MCP switch (403
 *    without it – Community has no plan, so it is off there), the DELETE
 *    does not;
 *  - the job installs the release with `url` + `force` and activates it on
 *    WordPress 6.8 or newer, deactivates and deletes it on disable, and sends
 *    `user.instance.wordpress_mcp.*_finished|failed`;
 *  - `wp_mcp_get`, `wp_mcp_enable` and `wp_mcp_disable` are the page's
 *    routes as MCP tools (a REST key calls the routes themselves);
 *  - another project type gets the WordPress endpoints' 422.
 */
class WordPressMcpTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const WP = 'engine.example.com/api/projects/wpsite/wp';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user, string $type = Application::TYPE_WORDPRESS): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => $type]);

        return $application;
    }

    /**
     * The service a project belongs to, with the plan's WordPress MCP switch
     * and client config template (a paid plan's Developer Tools).
     */
    private function planWithMcp(bool $enabled, string $template = ''): void
    {
        $inner = $this->app->make(ServiceDirectory::class);
        $this->app->instance(ServiceDirectory::class, new class($inner, $enabled, $template) implements ServiceDirectory
        {
            public function __construct(
                private readonly ServiceDirectory $inner,
                private readonly bool $enabled,
                private readonly string $template,
            ) {}

            public function forUser(Authenticatable $user): array
            {
                return $this->inner->forUser($user);
            }

            public function findForUser(Authenticatable $user, int $id): ?HostingService
            {
                return $this->inner->findForUser($user, $id);
            }

            public function ofApplication(Application $application): HostingService
            {
                $service = $this->inner->ofApplication($application);

                return new HostingService(
                    $service->id,
                    $service->planName,
                    wordpressMcpEnabled: $this->enabled,
                    wordpressMcpConfigTemplate: $this->template,
                );
            }

            public function applicationsOf(HostingService $service, array $applications): array
            {
                return $this->inner->applicationsOf($service, $applications);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $plugin
     */
    private function fakePlugin(bool $installed, array $plugin = [], int $endpoint = 200, int $plainEndpoint = 404): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244 -> `{data:{plugin,installed}}`
            self::WP.'/plugins/mcp-adapter/installed*' => Http::response(['data' => ['plugin' => 'mcp-adapter', 'installed' => $installed]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:192 -> `{data:{name,status,…}}`
            self::WP.'/plugins/mcp-adapter*' => Http::response(['data' => array_merge(['name' => 'mcp-adapter', 'status' => 'active'], $plugin)]),
            // External: the site's WordPress MCP Adapter server (old `AbstractMcp::checkEndpointHealth()`)
            'https://wpsite.example.com/wp-json/mcp/mcp-adapter-default-server' => Http::response([], $endpoint),
            // External: the same route on a site with plain permalinks (WordPress `?rest_route=`)
            'https://wpsite.example.com/?rest_route=/mcp/mcp-adapter-default-server' => Http::response([], $plainEndpoint),
        ]);
    }

    /**
     * @return array<string, array{string, string, string, list<string>}>
     */
    public static function mcpRoutes(): array
    {
        return [
            'read' => ['client-area.projects.wordpress.mcp.show', 'GET', 'show', ['api', 'auth', 'activity', 'user-action', RefuseInactiveServiceWrites::class, ForgetAppHealthAfterWrites::class, 'closure']],
            'enable' => ['client-area.projects.wordpress.mcp.enable', 'POST', 'store', ['api', 'auth', 'activity', 'user-action', RefuseInactiveServiceWrites::class, ForgetAppHealthAfterWrites::class, 'privilege:wordpress.manage_mcp', 'closure']],
            'disable' => ['client-area.projects.wordpress.mcp.disable', 'DELETE', 'destroy', ['api', 'auth', 'activity', 'user-action', RefuseInactiveServiceWrites::class, ForgetAppHealthAfterWrites::class, 'privilege:wordpress.manage_mcp', 'closure']],
        ];
    }

    /**
     * @param  list<string>  $middleware
     */
    #[DataProvider('mcpRoutes')]
    public function test_the_route_has_its_exact_stack(string $name, string $method, string $action, array $middleware): void
    {
        $route = Route::getRoutes()->getByName($name);

        $this->assertNotNull($route, $name.' is not registered');
        $this->assertSame('api/projects/{application}/wordpress/mcp', $route->uri());
        $this->assertContains($method, $route->methods());
        $this->assertSame(WordPressMcpController::class.'@'.$action, $route->getActionName());
        $this->assertSame($middleware, array_map(
            static fn (mixed $entry): string => is_string($entry) ? $entry : 'closure',
            $route->gatherMiddleware(),
        ));
    }

    public function test_the_read_answers_the_connector_state(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakePlugin(installed: true);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:19
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp-state.ts:41 (data.data), :301 (config_json)
        $response = $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/mcp")
            ->assertOk()
            ->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.endpoint', 'https://wpsite.example.com/wp-json/mcp/mcp-adapter-default-server')
            ->assertJsonPath('data.health_check', ['status' => 'ok', 'http_code' => 200]);

        $config = json_decode((string) $response->json('data.config_json'), true);
        $this->assertSame('https://wpsite.example.com/wp-json/mcp/mcp-adapter-default-server', $config['mcpServers']['wordpress']['env']['WP_API_URL'] ?? null);
        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://wpsite.example.com/wp-json/mcp/mcp-adapter-default-server'
            && $request['method'] === 'initialize');
    }

    public function test_the_read_tells_a_missing_endpoint_and_a_missing_plugin(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->fakePlugin(installed: true, endpoint: 404);
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:19
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/use-wordpress-mcp.ts:49 (data.data)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/mcp")
            ->assertOk()
            ->assertJsonPath('data.state', 'endpoint_unavailable')
            ->assertJsonPath('data.health_check', ['status' => 'endpoint_not_found', 'http_code' => 404]);
    }

    public function test_a_site_on_plain_permalinks_uses_the_rest_route_endpoint(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // A fresh install has no permalink structure: no /wp-json/ rewrite, the
        // query form answers (401 without an application password).
        $this->fakePlugin(installed: true, endpoint: 404, plainEndpoint: 401);
        $plain = 'https://wpsite.example.com/?rest_route=/mcp/mcp-adapter-default-server';

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:19
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp-state.ts:41 (data.data), :301 (config_json)
        $response = $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/mcp")
            ->assertOk()
            ->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.endpoint', $plain)
            ->assertJsonPath('data.health_check', ['status' => 'ok', 'http_code' => 401]);

        $config = json_decode((string) $response->json('data.config_json'), true);
        $this->assertSame($plain, $config['mcpServers']['wordpress']['env']['WP_API_URL'] ?? null);
    }

    public function test_an_inactive_or_absent_plugin_is_disabled(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->fakePlugin(installed: false);
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:19
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/use-wordpress-mcp.ts:49 (data.data)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/mcp")
            ->assertOk()
            ->assertJsonPath('data.state', 'disabled');
    }

    public function test_the_plan_template_is_the_client_config(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->planWithMcp(true, '{"url": "{{endpoint}}", "api": "{{wp_api_url}}"}');
        $this->fakePlugin(installed: true, plugin: ['status' => 'inactive']);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:19
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp-state.ts:41 (config_json)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/mcp")
            ->assertOk()
            ->assertJsonPath('data.state', 'disabled')
            ->assertJsonPath('data.config_json', '{"url": "https://wpsite.example.com/wp-json/mcp/mcp-adapter-default-server", "api": "https://wpsite.example.com/wp-json/mcp/mcp-adapter-default-server"}');
    }

    public function test_the_writes_answer_403_without_the_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->planWithMcp(true);
        $this->denyPrivilege('wordpress.manage_mcp');
        Queue::fake();

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:25
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/mcp")->assertForbidden();
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:30
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/wordpress/mcp")->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_the_plan_switch_gates_the_enable_only(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();

        // Community: no plan turns WordPress MCP on.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:25
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/use-wordpress-mcp.ts:141 (message)
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/mcp")
            ->assertForbidden()
            ->assertJsonPath('message', WordPressMcpController::NOT_ON_PLAN);
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:30
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/use-wordpress-mcp.ts:80 (the answer is ignored)
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/wordpress/mcp")
            ->assertOk()
            ->assertExactJson(['success' => true]);
        Queue::assertPushed(WordPressMcpJob::class, static fn (WordPressMcpJob $job): bool => $job->action === WordPressMcpJob::DISABLE);
    }

    public function test_a_plan_with_wordpress_mcp_queues_the_enable(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->planWithMcp(true);
        Queue::fake();

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:25
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/use-wordpress-mcp.ts:80 (the answer is ignored)
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/mcp")
            ->assertOk()
            ->assertExactJson(['success' => true]);
        Queue::assertPushed(WordPressMcpJob::class, static fn (WordPressMcpJob $job): bool => $job->action === WordPressMcpJob::ENABLE
            && $job->applicationId === $application->id);
    }

    public function test_the_page_is_three_mcp_tools_over_its_routes(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        $this->planWithMcp(true);
        $this->fakePlugin(true);
        Queue::fake();
        config(['sanctum.stateful' => []]);
        $this->app['auth']->forgetGuards();
        $key = (string) app(UserApiTokens::class)->create($user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];

        $state = $this->toolCall($key, 'wp_mcp_get', ['name' => 'wpsite']);
        $this->assertFalse($state['isError'] ?? true);
        // The tool answers the route's own body, `{data: {state, …}}`, as its `data`.
        $this->assertSame('active', json_decode((string) ($state['content'][0]['text'] ?? ''), true)['data']['data']['state'] ?? null);

        $this->assertFalse($this->toolCall($key, 'wp_mcp_enable', ['name' => 'wpsite'])['isError'] ?? true);
        $this->assertFalse($this->toolCall($key, 'wp_mcp_disable', ['name' => 'wpsite', 'confirm' => true])['isError'] ?? true);
        Queue::assertPushed(WordPressMcpJob::class, static fn (WordPressMcpJob $job): bool => $job->action === WordPressMcpJob::ENABLE);
        Queue::assertPushed(WordPressMcpJob::class, static fn (WordPressMcpJob $job): bool => $job->action === WordPressMcpJob::DISABLE);
    }

    public function test_another_project_type_gets_422(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user, Application::TYPE_CUSTOM);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-mcp/wordpress-mcp.api.ts:19
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/mcp")->assertStatus(422);
    }

    public function test_the_enable_job_installs_the_release_and_activates_it(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        $this->fakeEngineWordPressCore('wpsite', ['version' => '6.8.1']);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:292 (`url` + `force`: the custom ZIP install)
            self::WP.'/plugins/install*' => Http::response(['data' => ['plugin' => 'mcp-adapter']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:341
            self::WP.'/plugins/mcp-adapter/activate*' => Http::response(['data' => ['plugin' => 'mcp-adapter']]),
        ]);

        app()->call([new WordPressMcpJob($application->id, WordPressMcpJob::ENABLE), 'handle']);

        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/wp/plugins/install')
            && $request['url'] === WordPressMcp::PACKAGE_URL
            && $request['force'] === true
            && ! isset($request['slug']));
        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/wp/plugins/mcp-adapter/activate'));
        Notification::assertSentTo($user, ApplicationNotification::class, static fn (ApplicationNotification $n): bool => $n->broadcastType() === 'user.instance.wordpress_mcp.enable_finished');
    }

    public function test_the_enable_job_refuses_an_old_wordpress(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        $this->fakeEngineWordPressCore('wpsite', ['version' => '6.7.2']);

        app()->call([new WordPressMcpJob($application->id, WordPressMcpJob::ENABLE), 'handle']);

        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/wp/plugins'));
        Notification::assertSentTo($user, ApplicationNotification::class, static fn (ApplicationNotification $n): bool => $n->broadcastType() === 'user.instance.wordpress_mcp.enable_failed'
            && ($n->payload['message'] ?? null) === WordPressMcp::WORDPRESS_TOO_OLD);
    }

    public function test_the_disable_job_deactivates_and_deletes_the_plugin(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            self::WP.'/plugins/mcp-adapter/installed*' => Http::response(['data' => ['plugin' => 'mcp-adapter', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:385
            self::WP.'/plugins/mcp-adapter/deactivate*' => Http::response(['data' => ['plugin' => 'mcp-adapter']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:473
            self::WP.'/plugins/mcp-adapter*' => Http::response(['data' => ['plugin' => 'mcp-adapter']]),
        ]);

        app()->call([new WordPressMcpJob($application->id, WordPressMcpJob::DISABLE), 'handle']);

        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/wp/plugins/mcp-adapter/deactivate'));
        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/wp/plugins/mcp-adapter'));
        Notification::assertSentTo($user, ApplicationNotification::class, static fn (ApplicationNotification $n): bool => $n->broadcastType() === 'user.instance.wordpress_mcp.disable_finished');
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $key, string $tool, array $arguments): array
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }
}
