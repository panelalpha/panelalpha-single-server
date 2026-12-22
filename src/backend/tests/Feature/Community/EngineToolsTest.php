<?php

namespace Tests\Feature\Community;

use App\Models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\UserApi\EngineMcpCalls;
use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use PanelAlpha\ClientArea\UserApi\Tools\TaskTool;
use PanelAlpha\ClientArea\UserApi\UserApiCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The panel's tools for the Engine operations the Client Area has no route
 * for ({@see EngineTool}): `<panel>/mcp` checks the key and the project as
 * for any panel tool, then runs the operation on the project's Engine with
 * the panel's own Engine token. Only the arguments a tool declares reach the
 * Engine, each where the operation takes it (path, query or body).
 */
final class EngineToolsTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
    }

    public function test_a_tool_runs_its_operation_on_the_projects_engine_with_the_panels_own_token(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(), {exit_code, stdout, stderr}
        Http::fake(['engine.example.com/api/projects/site1/wp/command' => Http::response(['exit_code' => 0, 'stdout' => 'akismet', 'stderr' => ''])]);
        $key = $this->key();

        $result = $this->toolCall($key, 'wp_cli_run', ['name' => 'site1', 'args' => ['plugin', 'list']]);

        $this->assertFalse($result['isError']);
        $this->assertSame(['exit_code' => 0, 'stdout' => 'akismet', 'stderr' => ''], $this->data($result));
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::ENGINE.'/projects/site1/wp/command'
            && $request->data() === ['args' => ['plugin', 'list']]
            && $request->header('Authorization') === ['Bearer 1|test-token']);
    }

    /**
     * WordPress stores a name of any length, after a WP-CLI run of several seconds.
     */
    public function test_an_application_password_name_has_at_most_255_characters(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpApplicationPasswordController.php:112 -> store(), {user, name, password}
        Http::fake(['engine.example.com/api/projects/site1/wp/users/1/application-passwords' => Http::response(['data' => ['user' => '1', 'name' => 'é', 'password' => 'x']])]);
        $rest = ['Authorization' => 'Bearer '.$this->restKey()];
        $path = '/api/projects/'.Application::query()->value('id').'/wp/users/1/application-passwords';

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:89
        $this->postJson($path, ['app_name' => str_repeat('é', 256)], $rest)->assertStatus(422);
        $result = $this->toolCall($this->key(), 'wp_app_password_create', ['name' => 'site1', 'user' => '1', 'app_name' => str_repeat('é', 256)]);
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('`app_name` must be at most 255 characters.', $this->text($result));
        Http::assertNothingSent();

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:89
        $this->postJson($path, ['app_name' => str_repeat('é', 255)], $rest)->assertSuccessful();
        Http::assertSent(static fn (Request $request): bool => $request->data() === ['name' => str_repeat('é', 255)]);
    }

    /**
     * A WP-CLI command the Engine took and had not finished when the call
     * timed out (cURL 28 after connecting) keeps running: calling it an outage
     * would make a retry run it twice.
     */
    public function test_a_command_still_running_when_the_call_times_out_is_not_called_an_outage(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run() (still running when the panel stops waiting)
        Http::fake(['engine.example.com/api/projects/site1/wp/command' => static fn (Request $request) => new RejectedPromise(new ConnectException(
            'cURL error 28: Operation timed out after 50002 milliseconds with 0 bytes received',
            new Psr7Request('POST', $request->url()),
            null,
            ['errno' => 28, 'connect_time' => 0.002, 'primary_ip' => TestNetwork::PRIVATE_10],
        ))]);

        $result = $this->toolCall($this->key(), 'wp_cli_run', ['name' => 'site1', 'args' => ['eval', 'sleep(60);']]);

        $this->assertTrue($result['isError']);
        $this->assertSame(EngineMcpCalls::STILL_RUNNING, $this->text($result));
    }

    public function test_an_argument_fills_a_path_placeholder_or_the_query_where_the_operation_takes_it(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:189 -> rename(), the MysqlUser
            'engine.example.com/api/projects/site1/mysql/users/site1_old/rename' => Http::response(['id' => 3, 'user_id' => 10, 'user' => 'site1_new']),
            // Engine: core/app/Http/Controllers/User/DeployHookController.php:261 -> destroy(), 204
            'engine.example.com/api/projects/site1/git/deploy-hook*' => Http::response(null, 204),
        ]);
        $key = $this->key();

        // The Engine's own `name` field is the tool's `new_dbuser`: `name` is always the project.
        $this->toolCall($key, 'mysql_user_rename', ['name' => 'site1', 'dbuser' => 'site1_old', 'new_dbuser' => 'site1_new']);
        $this->toolCall($key, 'git_deploy_hook_delete', ['name' => 'site1', 'path' => 'project', 'confirm' => true]);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::ENGINE.'/projects/site1/mysql/users/site1_old/rename'
            && $request->data() === ['name' => 'site1_new']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === self::ENGINE.'/projects/site1/git/deploy-hook?path=project');
    }

    /**
     * The Engine does not rewrite wp-config.php: renaming the MySQL user a WordPress site connects as, or changing
     * its password, through the Engine's own operation (REST route or MCP tool) updates DB_USER / DB_PASSWORD, as
     * the Client Area's user update does.
     */
    public function test_a_wordpress_site_follows_a_rename_and_a_password_change_of_its_user_over_rest_and_mcp(): void
    {
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active', 'type' => Application::TYPE_WORDPRESS, 'engine_payload' => ['details' => ['mysql_prefix' => 'site2_']]]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67 (the list read before and after each change)
            'engine.example.com/api/projects/site2/wp/config?*' => Http::sequence()
                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
                ->push(['data' => [['name' => 'DB_NAME', 'value' => 'site2_wp', 'type' => 'constant'], ['name' => 'DB_USER', 'value' => 'site2_wp', 'type' => 'constant']]])
                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
                ->push(['data' => [['name' => 'DB_NAME', 'value' => 'site2_wp', 'type' => 'constant'], ['name' => 'DB_USER', 'value' => 'site2_wp2', 'type' => 'constant']]])
                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
                ->push(['data' => [['name' => 'DB_NAME', 'value' => 'site2_wp', 'type' => 'constant'], ['name' => 'DB_USER', 'value' => 'site2_wp2', 'type' => 'constant']]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/site2/wp/config/*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:189 -> rename(), the MysqlUser
            'engine.example.com/api/projects/site2/mysql/users/site2_wp/rename' => Http::response(['data' => ['id' => 3, 'user_id' => 10, 'user' => 'site2_wp2']]),
            // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:278 -> changePassword()
            'engine.example.com/api/projects/site2/mysql/users/*/change-password' => Http::response(['data' => ['id' => 3, 'user_id' => 10, 'user' => 'site2_wp2']]),
        ]);

        $this->putJson('/api/projects/2/mysql/users/site2_wp/rename', ['new_dbuser' => 'wp2'], ['Authorization' => 'Bearer '.$this->restKey()])->assertOk();
        $this->app['auth']->forgetGuards();
        // The Engine takes the user without its prefix too.
        $this->assertFalse($this->toolCall($this->key(), 'mysql_user_change_password', ['name' => 'site2', 'dbuser' => 'wp2', 'password' => 'New-Password1!'])['isError']);
        // Another user of the project: wp-config.php is left alone.
        $this->assertFalse($this->toolCall($this->key(), 'mysql_user_change_password', ['name' => 'site2', 'dbuser' => 'site2_app', 'password' => 'Other-Password1!'])['isError']);

        $calls = Http::recorded()->map(static fn (array $pair): string => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
        $this->assertSame([
            'GET /api/projects/site2/wp/config',
            'PUT /api/projects/site2/mysql/users/site2_wp/rename',
            'PUT /api/projects/site2/wp/config/DB_USER',
            'GET /api/projects/site2/wp/config',
            'PUT /api/projects/site2/mysql/users/wp2/change-password',
            'PUT /api/projects/site2/wp/config/DB_PASSWORD',
            'GET /api/projects/site2/wp/config',
            'PUT /api/projects/site2/mysql/users/site2_app/change-password',
        ], $calls);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/wp/config/DB_USER') && $request['value'] === 'site2_wp2' && $request['type'] === 'constant');
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/wp/config/DB_PASSWORD') && $request['value'] === 'New-Password1!' && $request['type'] === 'constant');
    }

    public function test_an_engine_refusal_is_the_tools_error_with_the_engines_message(): void
    {
        // Engine: core/app/Http/Controllers/User/DeployHookController.php:261 -> destroy() (404 when the checkout has no hook)
        Http::fake(['engine.example.com/api/projects/site1/git/deploy-hook' => Http::response(['message' => 'This checkout has no deploy hook.'], 404)]);

        $result = $this->toolCall($this->key(), 'git_deploy_hook_delete', ['name' => 'site1', 'confirm' => true]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('This checkout has no deploy hook.', $this->text($result));
    }

    public function test_a_missing_placeholder_a_tool_the_key_may_not_call_or_another_project_never_reach_the_engine(): void
    {
        $this->assertStringContainsString('Pass `dbuser`', $this->text($this->toolCall($this->key(), 'mysql_user_rename', ['name' => 'site1', 'new_dbuser' => 'x'])));
        $this->assertTrue($this->toolCall($this->key(['project_list']), 'wp_cli_run', ['name' => 'site1', 'args' => ['plugin', 'list']])['isError']);
        $this->assertTrue($this->toolCall($this->key(), 'wp_cli_run', ['name' => 'elsewhere', 'args' => ['plugin', 'list']])['isError']);

        Http::assertNothingSent();
    }

    public function test_the_browser_and_a_rest_key_run_an_engine_operation_on_its_own_client_area_route(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(), {exit_code, stdout, stderr}
        Http::fake(['engine.example.com/api/projects/site1/wp/command' => Http::response(['exit_code' => 0, 'stdout' => 'akismet', 'stderr' => ''])]);

        $this->actingAs($this->owner)->postJson('/api/projects/1/wp/command', ['args' => ['plugin', 'list']])
            ->assertOk()
            ->assertExactJson(['exit_code' => 0, 'stdout' => 'akismet', 'stderr' => '']);
        $this->app['auth']->forgetGuards();

        $plain = $this->restKey();
        $this->postJson('/api/projects/1/wp/command', ['args' => ['plugin', 'list']], ['Authorization' => 'Bearer '.$plain])->assertOk();

        // Each write is in the project's activity under the tool's name.
        $this->assertSame([['tool' => 'wp_cli_run'], ['tool' => 'wp_cli_run']], ActivityLog::query()->where('action', ProjectToolRoutes::ACTIVITY)->pluck('payload')->all());
        Http::assertSentCount(2);
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/projects/site1/wp/command'
            && $request->data() === ['args' => ['plugin', 'list']]
            && $request->header('Authorization') === ['Bearer 1|test-token']);
    }

    /** A command can print far more than the panel can hold; that is a refusal with the reason, not a 500. */
    public function test_a_command_whose_output_is_too_large_is_refused_with_the_reason(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(), {exit_code, stdout, stderr}
        Http::fake(['engine.example.com/api/projects/site1/wp/command' => Http::response(['exit_code' => 0, 'stdout' => str_repeat('q', 33 * 1024 * 1024), 'stderr' => ''])]);

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:5 (new: the wp_cli_run tool's own route; no page calls it)
        $response = $this->actingAs($this->owner)->postJson('/api/projects/1/wp/command', ['args' => ['eval', 'echo str_repeat("q", 33 * 1024 * 1024);']]);

        $response->assertStatus(422);
        $this->assertStringContainsString('larger than 32 MB', (string) $response->json('message'));
        $this->assertStringNotContainsString('qqqq', (string) $response->getContent());
    }

    public function test_a_refused_panel_token_is_the_unavailable_server_on_a_tools_route_not_a_401(): void
    {
        // Engine: core/app/Http/Middleware/Authenticate.php:15-23 -> a refused token, 401 {message: Unauthenticated.}
        Http::fake(['engine.example.com/api/*' => Http::response(['message' => 'Unauthenticated.'], 401)]);
        $plain = $this->restKey();

        foreach (['/api/projects/1/env-vars', '/api/projects/1/files/stat?path=index.php', '/api/projects/1/app/info', '/api/projects/1/domains/site1.example.com'] as $uri) {
            // CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:304 (a project tool route; a REST client given `<panel>/api` calls each with its key)
            $response = $this->getJson($uri, ['Authorization' => 'Bearer '.$plain]);

            $response->assertStatus(503);
            $this->assertSame(['message' => EngineText::SAFE_UNAVAILABLE], $response->json(), $uri);
        }

        $this->assertSame(EngineText::SAFE_UNAVAILABLE, $this->text($this->toolCall($this->key(), 'app_info', ['name' => 'site1'])));
    }

    public function test_a_bad_or_expired_user_api_key_is_still_refused_with_401(): void
    {
        $expired = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::REST, uniqid('CI '), null, '1h')['plain_text_token'];
        $this->travel(2)->hours();

        foreach (['Bearer 1|not-a-key', 'Bearer '.$expired] as $authorization) {
            // CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:304 (a project tool route; a REST client given `<panel>/api` calls it with its key)
            $this->getJson('/api/projects/1/app/info', ['Authorization' => $authorization])->assertUnauthorized();
            $this->app['auth']->forgetGuards();
        }

        Http::assertNothingSent();
    }

    public function test_a_tools_route_holds_a_key_to_the_operations_it_was_given(): void
    {
        $limited = $this->restKey(['GET /labels']);

        $refused = $this->postJson('/api/projects/1/wp/command', ['args' => ['plugin', 'list']], ['Authorization' => 'Bearer '.$limited])->assertForbidden();

        $this->assertSame('This key may not call POST /projects/{application}/wp/command.', $refused->json('message'));
        Http::assertNothingSent();
    }

    public function test_a_tools_route_holds_the_user_to_their_privileges_on_the_project(): void
    {
        // The owner with no privilege on the project, as a share without SSH would be.
        $this->app->instance(AccessResolver::class, new readonly class(app(AccessResolver::class)) implements AccessResolver
        {
            public function __construct(private AccessResolver $inner) {}

            public function privileges(Authenticatable $user, Application $application): array
            {
                return [];
            }

            public function allows(Authenticatable $user, Application $application, string $privilege): bool
            {
                return false;
            }

            public function allowsUser(Authenticatable $user, string $privilege): bool
            {
                return $this->inner->allowsUser($user, $privilege);
            }

            public function usersFor(Application $application): Collection
            {
                return $this->inner->usersFor($application);
            }
        });

        $refused = $this->actingAs($this->owner)->postJson('/api/projects/1/ssh/command', ['command' => 'ls'])->assertForbidden();

        $this->assertSame('Your access to this project does not allow ssh_run.', $refused->json('message'));
        Http::assertNothingSent();
    }

    public function test_a_task_route_answers_only_the_projects_own_tasks(): void
    {
        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        Http::fake(['engine.example.com/api/tasks/7' => Http::response(['data' => ['id' => 7, 'username' => 'elsewhere', 'status' => 'finished']])]);

        $answer = $this->actingAs($this->owner)->getJson('/api/projects/1/tasks/7')->assertNotFound();

        $this->assertSame(TaskTool::UNKNOWN, $answer->json('message'));
    }

    public function test_every_tool_without_a_client_area_route_has_its_own(): void
    {
        $catalogue = app(McpToolCatalogue::class);
        $routes = app('router')->getRoutes();

        foreach ($catalogue->classes() as $class) {
            $uri = ProjectToolRoutes::uriOf($class);
            if ($uri === null) {
                continue;
            }
            $route = $routes->getByName((string) ProjectToolRoutes::nameOf($class));
            $this->assertNotNull($route, $class::NAME.' has its own route.');
            $this->assertSame('api/'.$uri, $route->uri());
            $this->assertContains($class::METHOD, $route->methods());
            $this->assertSame($class, $catalogue->toolOfRoute((string) $route->getName()));
        }
    }

    public function test_a_path_argument_never_leads_to_another_operation_or_project(): void
    {
        $key = $this->key();
        $notAName = 'may not be `.` or `..`';
        foreach ([
            ['wp_option_get', ['option' => '../../../tpl'], $notAName],
            ['wp_option_get', ['option' => '%2E%2E'], $notAName],
            ['wp_option_get', ['option' => 'a\\b'], $notAName],
            ['project_setting_get', ['key' => '..'], $notAName],
            ['tunnel_delete', ['domain' => 'shop.example.com', 'hostname' => '..', 'confirm' => true], $notAName],
            // An id is an integer before it is a path.
            ['backup_get', ['id' => '..'], '`id` must be an integer.'],
            // A tool that runs a Client Area route: never another route.
            ['domain_delete', ['domain' => '../../../user-api/tokens', 'confirm' => true], $notAName],
            ['domain_delete', ['domain' => '..', 'confirm' => true], $notAName],
        ] as [$tool, $arguments, $refusal]) {
            $result = $this->toolCall($key, $tool, ['name' => 'site1', ...$arguments]);
            $this->assertTrue($result['isError'], $tool);
            $this->assertStringContainsString($refusal, $this->text($result), $tool);
        }

        // CA: src/frontend/client-area/src/entities/project/project-settings.api.ts:35 (new: a REST client given `<panel>/api` calls the tool's route with its key)
        $this->getJson('/api/projects/1/settings/%2E%2E', ['Authorization' => 'Bearer '.$this->restKey()])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        // The Client Area's own routes build Engine paths too: the Engine client refuses the path.
        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85 (a domain named `..`)
        $this->actingAs($this->owner)->deleteJson('/api/server-accounts/1/domains/%2E%2E')->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_a_tool_takes_only_arguments_of_the_types_it_declares(): void
    {
        $key = $this->key();

        $this->assertSame('`args` must be a list.', $this->text($this->toolCall($key, 'wp_cli_run', ['name' => 'site1', 'args' => 'plugin list'])));
        $this->assertSame('`new_dbuser` must be a string.', $this->text($this->toolCall($key, 'mysql_user_rename', ['name' => 'site1', 'dbuser' => 'site1_old', 'new_dbuser' => ['site1_new']])));
        $this->assertSame('Pass `args` to call wp_cli_run.', $this->text($this->toolCall($key, 'wp_cli_run', ['name' => 'site1'])));
        Http::assertNothingSent();

        // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
        Http::fake(['engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => ['id' => 5, 'status' => 'completed']])]);
        // A REST path or query value comes as a string: an integer argument reads it as one.
        $this->getJson('/api/projects/1/backups/5', ['Authorization' => 'Bearer '.$this->restKey()])->assertOk();
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/projects/site1/backups/5');
    }

    public function test_every_engine_tool_is_an_engine_route_and_declares_the_arguments_it_sends(): void
    {
        $routes = array_flip(array_filter(array_map('trim', [
            ...(array) file(base_path('tests/Feature/Docs/engine-2-3-0-routes.txt')),
            ...(array) file(base_path('tests/Feature/Docs/engine-2-4-0-routes.txt')),
        ])));
        $tools = array_values(array_filter(app(McpToolCatalogue::class)->classes(), static fn (string $class): bool => is_subclass_of($class, EngineTool::class)));

        $this->assertNotEmpty($tools);
        foreach ($tools as $class) {
            $this->assertArrayHasKey($class::ENGINE_PATH, $routes, $class::NAME.' calls an Engine route.');
            $declared = array_keys((array) ($class::definition()['inputSchema']['properties'] ?? []));
            foreach ([...array_values($class::PATH), ...array_values($class::QUERY), ...array_values($class::BODY)] as $argument) {
                $this->assertContains($argument, $declared, $class::NAME." declares `{$argument}`.");
            }
            preg_match_all('/\{(\w+)\}/', $class::ENGINE_PATH, $placeholders);
            foreach (array_diff($placeholders[1], ['username']) as $placeholder) {
                $this->assertContains($class::PATH[$placeholder] ?? $placeholder, $class::definition()['inputSchema']['required'], $class::NAME." requires the `{$placeholder}` it fills.");
            }
        }
    }

    public function test_no_engine_tool_is_offered_and_a_call_by_an_engine_tools_name_is_refused_saying_why(): void
    {
        $tools = app(UserApiCatalogue::class)->mcp();

        // Every tool a key can be given is the panel's; the Engine's catalogue is not read.
        $this->assertSame([true], array_values(array_unique(array_column($tools, 'panel'))));
        $names = array_column($tools, 'name');
        $this->assertContains('wp_cli_run', $names);
        // A panel tool that does what an Engine tool does has the Engine's name; the Free owner runs the server, so its tools are theirs too.
        $this->assertContains('wp_plugin_list', $names);
        $this->assertContains('project_overlay_set', $names);
        $this->assertContains('firewall_status', $names);

        $key = $this->key();
        $this->assertStringContainsString("project_clone is the panel's project_copy: call that instead.", $this->text($this->toolCall($key, 'project_clone', ['name' => 'site1'])));
        $this->assertStringContainsString("project_source_set is the panel's git_connect or project_deploy_upload or project_copy", $this->text($this->toolCall($key, 'project_source_set', ['name' => 'site1'])));
        $this->assertStringContainsString('metrics_latest: '.McpToolCatalogue::ADMINISTRATOR, $this->text($this->toolCall($key, 'metrics_latest', [])));
        $unknown = $this->toolCall($key, 'widget_list', ['name' => 'site1']);
        $this->assertTrue($unknown['isError']);
        $this->assertStringContainsString('There is no tool widget_list', $this->text($unknown));
        Http::assertNothingSent();
    }

    public function test_the_free_owner_sets_a_projects_overlay_and_its_limits_only_as_the_client_area_does(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ProjectOverlayController.php:57 -> update(), OverlayService::projectState()
            'engine.example.com/api/projects/site1/overlay' => Http::response(['html' => '<p>Sale</p>', 'position' => 'body_end', 'show_global' => true, 'global' => ['html' => '<p>Notice</p>', 'position' => 'body_end'], 'active' => true]),
        ]);
        $key = $this->key();

        $limits = $this->toolCall($key, 'project_update', ['name' => 'site1', 'memory_limit' => 512]);
        $overlay = $this->toolCall($key, 'project_overlay_set', ['name' => 'site1', 'html' => '<p>Sale</p>']);

        // The limits are the Client Area's Limits route, never the Engine's project update.
        $this->assertTrue($limits['isError']);
        $this->assertSame("project_update is the panel's project_limits_set: call that instead.", $this->text($limits));
        $this->assertFalse($overlay['isError']);
        Http::assertNotSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/projects/site1');
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::ENGINE.'/projects/site1/overlay'
            && $request->data() === ['html' => '<p>Sale</p>']);
    }

    public function test_the_owner_sets_the_site_password_and_reads_the_project_settings(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ProjectPasswordController.php:35 -> update(), the User
            'engine.example.com/api/projects/site1/password' => Http::response(['username' => 'site1']),
            // Engine: core/app/Http/Controllers/UserController.php:1034 -> show(), the refresh after the password write
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(1, 'site1', ['details' => ['password_protection' => true]])]),
            // Engine: core/app/Http/Controllers/User/ProjectSettingController.php:50 -> index(), {data: [...]}
            'engine.example.com/api/projects/site1/settings' => Http::response(['data' => [['key' => 'serve', 'value' => 'static', 'set' => true]]]),
        ]);
        $key = $this->key();

        $this->assertFalse($this->toolCall($key, 'project_password_set', ['name' => 'site1', 'password' => 's3cret'])['isError']);
        $this->assertSame([['key' => 'serve', 'value' => 'static', 'set' => true]], $this->data($this->toolCall($key, 'project_setting_list', ['name' => 'site1']))['data'] ?? null);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::ENGINE.'/projects/site1/password'
            && $request->data() === ['password' => 's3cret']
            && $request->header('Authorization') === ['Bearer 1|test-token']);
    }

    public function test_the_site_password_routes_refresh_the_project_mirror(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ProjectPasswordController.php:35 -> update() and :58 destroy(), the User
            'engine.example.com/api/projects/site1/password' => Http::response(['username' => 'site1']),
            // Engine: core/app/Http/Controllers/UserController.php:1034 -> show(), details.password_protection from UserResource.php:191
            'engine.example.com/api/projects/site1' => Http::sequence()
                // Engine: core/app/Http/Resources/UserResource.php:191 (password set)
                ->push(['data' => $this->engineProject(1, 'site1', ['details' => ['password_protection' => true]])])
                // Engine: core/app/Http/Resources/UserResource.php:191 (password removed)
                ->push(['data' => $this->engineProject(1, 'site1', ['details' => ['password_protection' => false]])]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:44 (new: the tool's own Client Area route; client-area-next SitePasswordCard.vue sets the site password through security.api.ts)
        $this->actingAs($this->owner)->putJson('/api/projects/1/password', ['password' => 's3cret'])->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/SitePasswordCard.vue:86 (the project; details.password_protection comes from the mirror and is read by client-area-next SitePasswordCard.vue)
        $this->assertTrue(Application::query()->where('engine_username', 'site1')->firstOrFail()->engine_payload['details']['password_protection']);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:49 (new: the tool's own Client Area route; client-area-next SitePasswordCard.vue removes the site password through security.api.ts)
        $this->actingAs($this->owner)->deleteJson('/api/projects/1/password')->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/SitePasswordCard.vue:86 (the project; details.password_protection comes from the mirror and is read by client-area-next SitePasswordCard.vue)
        $this->assertFalse(Application::query()->where('engine_username', 'site1')->firstOrFail()->engine_payload['details']['password_protection']);
    }

    public function test_restore_into_answers_the_panel_id_of_the_new_project(): void
    {
        // Another project first, so the panel's ids and the Engine's differ.
        $decoy = Application::query()->create(['engine_id' => 1, 'engine_username' => 'decoy', 'status' => 'active']);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:315 -> restoreInto(), 202 with the new User and the task
            'engine.example.com/api/projects/site1/backups/5/restore-into' => Http::response(['data' => $this->engineProject($decoy->id, 'shop2'), 'task_id' => 100], 202),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:142 (new: an API or MCP caller restores into a new project; the SPA restores in place only)
        $response = $this->actingAs($this->owner)->postJson('/api/projects/1/backups/5/restore-into', ['new_name' => 'shop2']);

        // The answer carries the panel's id; the Engine's id here is the decoy's panel id.
        $created = Application::query()->where('engine_username', 'shop2')->firstOrFail();
        $this->assertNotSame($decoy->id, $created->id);
        // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:142 (new: the caller reads the new project by `data.id`)
        $response->assertStatus(202)->assertJsonPath('data.id', $created->id)->assertJsonPath('data.username', 'shop2');
    }

    public function test_a_token_limited_to_some_projects_makes_no_project_from_a_backup(): void
    {
        Http::fake();
        $mcp = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, uniqid('Claude '), null, null, ['site1'])['plain_text_token'];
        $rest = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::REST, uniqid('CI '), null, null, ['site1'])['plain_text_token'];
        $refusal = 'This token is limited to some projects, so it may not call backup_restore_into.';

        $result = $this->toolCall($mcp, 'backup_restore_into', ['name' => 'site1', 'id' => 5, 'new_name' => 'shop2']);
        $this->assertTrue($result['isError']);
        $this->assertStringContainsString($refusal, $this->text($result));
        $this->app['auth']->forgetGuards();
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:142 (new: an API or MCP caller restores into a new project; the SPA restores in place only)
        $this->postJson('/api/projects/1/backups/5/restore-into', ['new_name' => 'shop2'], ['Authorization' => 'Bearer '.$rest])
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56-57 (new: the refusal's message, as the MCP tool answers it)
            ->assertJsonPath('message', $refusal);

        Http::assertNothingSent();
        $this->assertNull(Application::query()->where('engine_username', 'shop2')->first());
    }

    public function test_a_failed_mirror_refresh_does_not_turn_the_password_write_into_an_error(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ProjectPasswordController.php:35 -> update(), the User
            'engine.example.com/api/projects/site1/password' => Http::response(['username' => 'site1']),
            // Engine: core/app/Http/Controllers/UserController.php:1034 -> show(), down
            'engine.example.com/api/projects/site1' => Http::response(['message' => 'down'], 500),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:44 (new: the tool's own Client Area route; client-area-next SitePasswordCard.vue sets the site password through security.api.ts)
        $response = $this->actingAs($this->owner)->putJson('/api/projects/1/password', ['password' => 's3cret'])->assertOk();

        $response->assertJsonPath('username', 'site1');
    }

    /**
     * A refresh that fails outside the Engine exceptions (a 422 on the read is an EngineValidationException, a
     * created_at the mirror cannot parse fails in ApplicationSynchronizer::mirror()) is reported too, and the
     * password write keeps its 200.
     *
     * @return array<string, array{0: \Closure(self): \GuzzleHttp\Promise\PromiseInterface}>
     */
    public static function refreshFailures(): array
    {
        return [
            // Defensive (not an Engine shape): the project read refused with a 422, which the client throws as EngineValidationException
            'validation answer on the read' => [static fn (self $test) => Http::response(['message' => 'The given data was invalid.', 'errors' => ['username' => ['bad']]], 422)],
            // Defensive (not an Engine shape): a created_at that Carbon cannot parse, so the mirror's own write throws
            'payload the mirror cannot store' => [static fn (self $test) => Http::response(['data' => $test->engineProject(1, 'site1', ['created_at' => 'not a date'])])],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refreshFailures')]
    public function test_any_failed_mirror_refresh_keeps_the_password_write_answer(\Closure $read): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ProjectPasswordController.php:35 -> update(), the User
            'engine.example.com/api/projects/site1/password' => Http::response(['username' => 'site1']),
            // Defensive (not an Engine shape): the failing project read of refreshFailures()
            'engine.example.com/api/projects/site1' => $read($this),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:44 (new: the tool's own Client Area route; client-area-next SitePasswordCard.vue sets the site password through security.api.ts)
        $response = $this->actingAs($this->owner)->putJson('/api/projects/1/password', ['password' => 's3cret'])->assertOk();

        $response->assertJsonPath('username', 'site1');
    }

    public function test_the_slow_tools_use_the_long_engine_timeout_and_the_others_keep_the_default(): void
    {
        $spy = $this->spyEngineTimeout(Application::query()->where('engine_username', 'site1')->firstOrFail());
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpLanguageController.php:59 -> update(), {data: ...}
            'engine.example.com/api/projects/site1/wp/language' => Http::response(['data' => ['language' => 'pl_PL']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(), {exit_code, stdout, stderr}
            'engine.example.com/api/projects/site1/wp/command' => Http::response(['exit_code' => 0, 'stdout' => '', 'stderr' => '']),
        ]);

        // A WP-CLI command may run long (a search-replace, an import): it waits as the other slow tools do.
        $this->actingAs($this->owner)->postJson('/api/projects/1/wp/command', ['args' => ['plugin', 'list']])->assertOk();
        $this->assertSame(50, $spy->requestedTimeout);
        $spy->requestedTimeout = null;

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:27 (new: the tool's own Client Area route; client-area-next SiteLanguageSelect.vue calls it through wp-tools.api.ts, a slow tool with the longer timeout)
        $this->actingAs($this->owner)->putJson('/api/projects/1/wp/language', ['language' => 'pl_PL'])->assertOk();
        $this->assertSame(50, $spy->requestedTimeout);

        foreach (['WpSearchReplace', 'WpDatabaseImport', 'WpDatabaseExport', 'WpLanguageSet', 'FileFetch', 'WpCliRun'] as $tool) {
            $this->assertSame(50, \constant("PanelAlpha\\ClientArea\\UserApi\\Tools\\Engine\\{$tool}Tool::ENGINE_TIMEOUT_SECONDS"), $tool);
        }
        // An ordinary tool keeps the connection timeout.
        foreach (['WpPluginGet', 'WpCoreStatus'] as $tool) {
            $this->assertSame(0, \constant("PanelAlpha\\ClientArea\\UserApi\\Tools\\Engine\\{$tool}Tool::ENGINE_TIMEOUT_SECONDS"), $tool);
        }
        $this->assertSame(0, EngineTool::ENGINE_TIMEOUT_SECONDS);
    }

    /**
     * A language change while WordPress.org answered slower than WordPress's
     * own few-second limit: WP-CLI's failure is WordPress's HTML sentence with
     * a support-forum link and cURL's error, or the failed download of the
     * pack beside a home path. Both read as one plain sentence.
     */
    public function test_a_language_change_wordpress_org_did_not_answer_reads_as_one_plain_sentence(): void
    {
        $page = 'Warning: An unexpected error occurred. Something may be wrong with WordPress.org or this server&#8217;s configuration. '
            .'If you continue to have problems, please try the <a href="https://wordpress.org/support/forums/">support forums</a>. '
            .'"cURL error 28: Operation timed out after 3001 milliseconds with 0 bytes received"';
        $download = "Downloading translation from https://downloads.wordpress.org/translation/core/7.2/de_DE.zip...\n"
            .'Warning: Download failed. "cURL error 28: Operation timed out after 3001 milliseconds with 0 bytes received"'."\n"
            ."Warning: Could not clean up /home/site1/example.com/public_html/wp-content/upgrade/de_DE.\nError: No languages installed.";
        Http::fake([
            // Engine: core/app/System/Project/PhpHosting/WordPress/Language.php:20 -> Language::set (`wp language core install --activate`)
            // Engine: core/app/Http/Controllers/User/Wp/WordPressController.php:41 -> WordPressController::respond (WP-CLI's failure under `language`)
            'engine.example.com/api/projects/site1/wp/language' => Http::sequence()
                ->push(['message' => $page, 'errors' => ['language' => [$page]]], 422)
                // Engine: core/app/Http/Controllers/User/Wp/WordPressController.php:41-42 -> WordPressController::respond (the failed download under `language`)
                ->push(['message' => $download, 'errors' => ['language' => [$download]]], 422),
        ]);

        foreach ([1, 2] as $attempt) {
            // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:27
            $response = $this->actingAs($this->owner)->putJson('/api/projects/1/wp/language', ['language' => 'de_DE']);

            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/SiteLanguageSelect.vue:82 (the refusal's `message`)
            $response->assertStatus(422)
                ->assertJsonPath('message', 'WordPress could not download what it needs: the connection to WordPress.org or the download server failed or took too long. Please try again in a moment.');
            $this->assertStringNotContainsString('<a ', (string) $response->getContent(), "attempt {$attempt}");
        }
    }

    public function test_a_sign_in_link_is_made_by_the_client_areas_own_route(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:358 -> sso(), {data: {url}}
        Http::fake(['engine.example.com/api/projects/site1/wp/users/2/sso' => Http::response(['data' => ['url' => 'https://site1.example.com/?panelalpha_sso=tok']])]);
        Application::query()->where('engine_username', 'site1')->update(['type' => Application::TYPE_WORDPRESS]);

        $result = $this->toolCall($this->key(), 'wp_user_sso_create', ['name' => 'site1', 'user_id' => 2]);

        $this->assertFalse($result['isError'], $this->text($result));
        $this->assertSame(['sso_url' => 'https://site1.example.com/?panelalpha_sso=tok'], $this->data($result)['data'] ?? null);
    }

    public function test_the_free_owner_calls_the_servers_own_engine_tools_over_mcp_and_rest(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/FirewallController.php:61 -> status(), {data: {provider, enabled}}
            'engine.example.com/api/firewall/status' => Http::response(['data' => ['provider' => 'ufw', 'enabled' => true]]),
            // Engine: core/app/Http/Controllers/FirewallController.php:199 -> deleteRule(), {data: the rule removed}
            'engine.example.com/api/firewall/rules/7' => Http::response(['data' => ['id' => '7']]),
        ]);

        $result = $this->toolCall($this->key(), 'firewall_status', []);

        $this->assertFalse($result['isError'], $this->text($result));
        $this->assertSame(['provider' => 'ufw', 'enabled' => true], $this->data($result)['data'] ?? null);

        $status = $this->getJson('/api/server/firewall/status', ['Authorization' => 'Bearer '.$this->restKey()]);
        $status->assertOk();
        $this->assertTrue($status->json('data.enabled'));
        $this->deleteJson('/api/server/firewall/rules/7', [], ['Authorization' => 'Bearer '.$this->restKey()])->assertOk();

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET' && $request->url() === self::ENGINE.'/firewall/status');
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::ENGINE.'/firewall/rules/7');
        $this->assertSame(['tool' => 'firewall_rule_delete'], ActivityLog::query()->where('action', ProjectToolRoutes::SERVER_ACTIVITY)->sole()->payload);
    }

    /**
     * A field the tool declares nullable (`null switches it off`, `null for the
     * default`) reaches the Engine as null, over REST and MCP alike.
     */
    public function test_a_nullable_field_sent_as_null_reaches_the_engine_as_null(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/SystemBackupSettingsController.php:77 -> update(), the settings as stored
            'engine.example.com/api/system/backup-settings' => Http::response(['data' => ['nice' => null, 'ionice_class' => null]]),
            // Engine: core/app/Http/Controllers/SystemEngineAddressController.php:79 -> answer(), the address settings now
            'engine.example.com/api/system/engine-address' => Http::response(['data' => ['cert_domain' => null, 'cert_email' => null, 'default_tunnel' => null]]),
            // Engine: core/app/Http/Controllers/SystemPrewarmController.php:78 -> answer(), the prewarm settings now
            'engine.example.com/api/system/prewarm' => Http::response(['data' => ['images' => []]]),
            // Engine: core/app/Http/Controllers/SystemSitesDbController.php:80 -> answer(), the cache sizes now
            'engine.example.com/api/system/sites-db' => Http::response(['data' => [], 'recreated' => true]),
        ]);
        $rest = ['Authorization' => 'Bearer '.$this->restKey()];

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:189 (new: a REST client given `<panel>/api` calls the server tool's route with its key; the CA only lists the route in the REST catalogue)
        $this->putJson('/api/server/system/backup-settings', ['ionice_class' => null], $rest)->assertOk();
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:189 (new: a REST client given `<panel>/api` calls the server tool's route with its key; the CA only lists the route in the REST catalogue)
        $this->putJson('/api/server/system/prewarm', ['images' => null], $rest)->assertOk();
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:189 (new: a REST client given `<panel>/api` calls the server tool's route with its key; the CA only lists the route in the REST catalogue)
        $this->putJson('/api/server/system/sites-db', ['innodb_buffer_pool_size' => null], $rest)->assertOk();
        $result = $this->toolCall($this->key(), 'system_engine_address_set', ['cert_domain' => null]);

        $this->assertFalse($result['isError'], $this->text($result));
        foreach ([
            'backup-settings' => ['ionice_class' => null],
            'prewarm' => ['images' => null],
            'sites-db' => ['innodb_buffer_pool_size' => null],
            'engine-address' => ['cert_domain' => null],
        ] as $setting => $body) {
            Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/system/'.$setting
                && $request->method() === 'PUT'
                && $request->data() === $body);
        }
    }

    /**
     * An optional field the tool does not declare nullable, sent as null, is
     * left out as if not sent, so the tool's default still applies.
     */
    public function test_a_field_that_takes_no_null_sent_as_null_keeps_its_default(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/ModsecController.php:354 -> tailAuditLogFile(), the newest entries
            'engine.example.com/api/modsec/audit-log/files/*' => Http::response(['data' => []]),
        ]);

        $result = $this->toolCall($this->key(), 'modsec_audit_log_tail', ['filename' => 'audit.log', 'limit' => null]);

        $this->assertFalse($result['isError'], $this->text($result));
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/modsec/audit-log/files/audit.log/tail?limit=10');
    }

    /**
     * A server tool's `name` is its own field (`backup_container_create`: the
     * new store's name), never asked for as the project's username.
     */
    public function test_a_server_tools_missing_name_is_asked_for_as_its_own_field(): void
    {
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:189 (new: a REST client given `<panel>/api` calls the server tool's route with its key; the CA only lists the route in the REST catalogue)
        $refused = $this->postJson('/api/server/backup-containers', ['driver' => 'local', 'location' => '/opt/panelalpha/x'], ['Authorization' => 'Bearer '.$this->restKey()]);
        $refused->assertStatus(422);
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56-57 (new: the refusal's message, as the MCP tool answers it)
        $this->assertSame('Pass `name` to call backup_container_create.', $refused->json('message'));

        $result = $this->toolCall($this->key(), 'backup_container_create', ['driver' => 'local', 'location' => '/opt/panelalpha/x']);
        $this->assertTrue($result['isError'] ?? null, $this->text($result));
        $this->assertStringContainsString('Pass `name` to call backup_container_create.', $this->text($result));

        Http::assertNothingSent();
    }

    /**
     * What a setting's GET answers can be sent back: every field the Engine
     * takes reaches it, and the secrets' `*_set` flags it reads back are
     * left out.
     */
    public function test_a_server_setting_is_saved_with_the_fields_its_get_answers(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/SystemController.php:386 -> updateSslConfig(), auto_issuance is boolean|nullable
            'engine.example.com/api/system/ssl-config' => Http::response(['data' => ['auto_issuance' => false]]),
            // Engine: core/app/Http/Controllers/SystemBackupSettingsController.php:77 -> update(), the settings as stored
            'engine.example.com/api/system/backup-settings' => Http::response(['data' => ['nice' => null, 'ionice_class' => null, 'deleted_project_backup_days' => 7]]),
            // Engine: core/app/Http/Controllers/BackupContainerController.php:98 -> store(), BackupContainerResource
            'engine.example.com/api/backup-containers' => Http::response(['data' => ['id' => 4, 'read_only' => true]]),
            // Engine: core/app/Http/Controllers/BackupContainerController.php:150 -> update(), BackupContainerResource
            'engine.example.com/api/backup-containers/4' => Http::response(['data' => ['id' => 4, 'read_only' => false]]),
            // Engine: core/app/Http/Requests/Concerns/ValidatesEximConfig.php:114 -> withValidator(), the GET's `<secret>_set` flags are known
            'engine.example.com/api/system/exim-config' => Http::response(['data' => ['smarthost_provider' => 'none']]),
        ]);
        $rest = ['Authorization' => 'Bearer '.$this->restKey()];

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:189 (new: a REST client given `<panel>/api` calls the server tool's route with its key; the CA only lists the route in the REST catalogue)
        $this->putJson('/api/server/system/ssl-config', ['auto_issuance' => false], $rest)->assertOk();
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:189 (new: a REST client given `<panel>/api` calls the server tool's route with its key; the CA only lists the route in the REST catalogue)
        $this->putJson('/api/server/system/backup-settings', ['deleted_project_backup_days' => 7], $rest)->assertOk();
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:189 (new: a REST client given `<panel>/api` calls the server tool's route with its key; the CA only lists the route in the REST catalogue)
        $this->postJson('/api/server/backup-containers', ['name' => 'old', 'driver' => 'local', 'location' => '/opt/panelalpha/old', 'read_only' => true], $rest)->assertOk();
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:189 (new: a REST client given `<panel>/api` calls the server tool's route with its key; the CA only lists the route in the REST catalogue)
        $this->putJson('/api/server/backup-containers/4', ['read_only' => false], $rest)->assertOk();
        $result = $this->toolCall($this->key(), 'system_exim_config_set', ['smarthost_provider' => 'none', 'sendgrid_api_token_set' => false, 'smtp_password_set' => true]);

        $this->assertFalse($result['isError'], $this->text($result));
        foreach ([
            ['PUT', '/system/ssl-config', ['auto_issuance' => false]],
            ['PUT', '/system/backup-settings', ['deleted_project_backup_days' => 7]],
            ['POST', '/backup-containers', ['name' => 'old', 'driver' => 'local', 'location' => '/opt/panelalpha/old', 'read_only' => true]],
            ['PUT', '/backup-containers/4', ['read_only' => false]],
            ['PUT', '/system/exim-config', ['smarthost_provider' => 'none']],
        ] as [$method, $path, $body]) {
            Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.$path
                && $request->method() === $method
                && $request->data() === $body);
        }
    }

    public function test_a_key_limited_to_some_projects_reaches_no_server_tool(): void
    {
        $rest = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::REST, uniqid('CI '), null, null, ['site1'])['plain_text_token'];
        $mcp = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, uniqid('Claude '), null, null, ['site1'])['plain_text_token'];

        $this->getJson('/api/server/firewall/status', ['Authorization' => 'Bearer '.$rest])->assertForbidden();
        $this->assertStringContainsString('limited to some projects', $this->text($this->toolCall($mcp, 'firewall_status', [])));
        // A path value is one segment of the Engine path, never another operation.
        $this->assertStringContainsString('may not be `.` or `..`', $this->text($this->toolCall($this->key(), 'firewall_rule_delete', ['id' => '..'])));
        Http::assertNothingSent();
    }

    /**
     * The owner limits a key to some projects from the token dialog, in Community
     * as in the paid editions: over MCP and REST it reaches those projects only,
     * and no server tool. A key made for every project still reaches them all.
     */
    public function test_a_key_the_owner_limits_to_one_project_reaches_only_that_project_over_mcp_and_rest(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:174 -> show(), the domain
            'engine.example.com/api/projects/site1/domains/site1.example.com' => Http::response(['data' => ['domain' => 'site1.example.com']]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:174 -> show(), the domain
            'engine.example.com/api/projects/site2/domains/site2.example.com' => Http::response(['data' => ['domain' => 'site2.example.com']]),
            // Engine: core/app/Http/Controllers/FirewallController.php:61 -> status(), {data: {provider, enabled}}
            'engine.example.com/api/firewall/status' => Http::response(['data' => ['provider' => 'ufw', 'enabled' => true]]),
        ]);
        $site2 = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active']);
        $site1 = Application::query()->where('engine_username', 'site1')->firstOrFail();
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77 (new: the token dialog limits an MCP key to the projects picked)
        $mcp = (string) $this->postJson('/api/mcp-tokens', ['name' => 'Claude', 'projects' => ['site1']])
            // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:31 (new: the key's projects)
            ->assertCreated()->assertJsonPath('data.projects', ['site1'])->json('data.plain_text_token');
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: the token dialog limits a REST key to the projects picked)
        $rest = (string) $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'CI', 'projects' => [$site1->id]])
            // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:152 (new: the key's projects)
            ->assertCreated()->assertJsonPath('data.projects', ['site1'])->json('data.plain_text_token');
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77 (new: "All projects" sends no limit)
        $every = (string) $this->postJson('/api/mcp-tokens', ['name' => 'Every project', 'projects' => null])
            // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:31 (new: the key's projects, null for every one)
            ->assertCreated()->assertJsonPath('data.projects', null)->json('data.plain_text_token');
        $this->app['auth']->forgetGuards();

        $this->assertSame(['domain' => 'site1.example.com'], $this->data($this->toolCall($mcp, 'domain_get', ['name' => 'site1', 'domain' => 'site1.example.com']))['data'] ?? null);
        $other = $this->toolCall($mcp, 'domain_get', ['name' => 'site2', 'domain' => 'site2.example.com']);
        $this->assertTrue($other['isError']);
        $this->assertStringContainsString('may not reach that project', $this->text($other));
        // A project the user does not have is outside the limit too: the API document's refusal, not "no project".
        $elsewhere = Application::query()->create(['engine_id' => 2, 'engine_username' => 'elsewhere', 'status' => 'active']);
        // The mirror is fresh: looking the project up reads these rows, not an Engine sync.
        Cache::put('user-application:engine:1:synced-at', now(), 3600);
        $this->assertSame('This token may not reach that project.', $this->text($this->toolCall($mcp, 'domain_get', ['name' => 'elsewhere', 'domain' => 'elsewhere.example.com'])));
        $this->assertStringContainsString('limited to some projects', $this->text($this->toolCall($mcp, 'firewall_status', [])));

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (new: a REST client given `<panel>/api` calls a project's route with its key)
        $this->getJson('/api/projects/'.$site1->id, ['Authorization' => 'Bearer '.$rest])->assertOk();
        $this->app['auth']->forgetGuards();
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (new: a REST client given `<panel>/api` calls a project's route with its key)
        $this->assertSame('This key may not reach that project.', $this->getJson('/api/projects/'.$site2->id, ['Authorization' => 'Bearer '.$rest])->assertForbidden()->json('message'));
        $this->app['auth']->forgetGuards();
        // The operation is the key's; the project is not.
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (new: a REST client given `<panel>/api` calls a project's route with its key)
        $this->assertSame('This key may not reach that project.', $this->getJson('/api/projects/'.$elsewhere->id, ['Authorization' => 'Bearer '.$rest])->assertForbidden()->json('message'));
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/server/firewall/status', ['Authorization' => 'Bearer '.$rest])->assertForbidden();
        $this->app['auth']->forgetGuards();

        $this->assertSame(['domain' => 'site2.example.com'], $this->data($this->toolCall($every, 'domain_get', ['name' => 'site2', 'domain' => 'site2.example.com']))['data'] ?? null);
        $this->assertSame(['provider' => 'ufw', 'enabled' => true], $this->data($this->toolCall($every, 'firewall_status', []))['data'] ?? null);
        // The limited key's refusals never reached the Engine: site1's domain, then site2's and the firewall for the unlimited key.
        Http::assertSentCount(3);
    }

    /**
     * The owner changes the projects of a Connect AI key after it is made, with
     * the rules of the create: limited to one project it reaches that project
     * only and no server tool; `null` gives it every project again.
     */
    public function test_the_owner_changes_a_connect_ai_keys_projects_and_the_key_follows_the_new_limit(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:174 -> show(), the domain
            'engine.example.com/api/projects/site1/domains/site1.example.com' => Http::response(['data' => ['domain' => 'site1.example.com']]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:174 -> show(), the domain
            'engine.example.com/api/projects/site2/domains/site2.example.com' => Http::response(['data' => ['domain' => 'site2.example.com']]),
            // Engine: core/app/Http/Controllers/FirewallController.php:61 -> status(), {data: {provider, enabled}}
            'engine.example.com/api/firewall/status' => Http::response(['data' => ['provider' => 'ufw', 'enabled' => true]]),
        ]);
        $site2 = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active']);
        $this->actingAs($this->owner);

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77 (new: a key for every project)
        $created = $this->postJson('/api/mcp-tokens', ['name' => 'Claude'])->assertCreated();
        $id = (int) $created->json('data.id');
        $key = (string) $created->json('data.plain_text_token');

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:93 (new: the token dialog changes a key's projects)
        $this->putJson("/api/mcp-tokens/{$id}/projects", ['projects' => [$site2->id]])
            // CA reads: src/frontend/client-area/src/entities/mcp/mcp.api.ts:93 (new: the key's projects, by Engine username)
            ->assertOk()->assertJsonPath('data.projects', ['site2'])->assertJsonPath('data.id', $id);
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:93 (new: the field must be sent, so a forgotten one never lifts the limit)
        $this->putJson("/api/mcp-tokens/{$id}/projects", [])
            // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai.store.ts:38 (new: the error under the form)
            ->assertUnprocessable()->assertJsonValidationErrors('projects');
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:93 (new: a project the owner does not have is a 422, never dropped)
        $this->putJson("/api/mcp-tokens/{$id}/projects", ['projects' => ['site2', 'nosuchsite']])
            // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai.store.ts:38 (new: the error under the form)
            ->assertUnprocessable()->assertJsonValidationErrors('projects');
        $this->app['auth']->forgetGuards();

        $this->assertSame(['domain' => 'site2.example.com'], $this->data($this->toolCall($key, 'domain_get', ['name' => 'site2', 'domain' => 'site2.example.com']))['data'] ?? null);
        $other = $this->toolCall($key, 'domain_get', ['name' => 'site1', 'domain' => 'site1.example.com']);
        $this->assertTrue($other['isError']);
        $this->assertStringContainsString('may not reach that project', $this->text($other));
        $this->assertStringContainsString('limited to some projects', $this->text($this->toolCall($key, 'firewall_status', [])));

        $this->actingAs($this->owner);
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:93 (new: "All projects" lifts the limit)
        $this->putJson("/api/mcp-tokens/{$id}/projects", ['projects' => null])
            // CA reads: src/frontend/client-area/src/entities/mcp/mcp.api.ts:93 (new: the key's projects, null for every one)
            ->assertOk()->assertJsonPath('data.projects', null);
        $this->app['auth']->forgetGuards();

        $this->assertSame(['domain' => 'site1.example.com'], $this->data($this->toolCall($key, 'domain_get', ['name' => 'site1', 'domain' => 'site1.example.com']))['data'] ?? null);
        $this->assertSame(['provider' => 'ufw', 'enabled' => true], $this->data($this->toolCall($key, 'firewall_status', []))['data'] ?? null);
        // The limited key's refusals never reached the Engine.
        Http::assertSentCount(3);
    }

    public function test_the_free_owner_reads_one_of_a_projects_domains(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:174 -> show(), the domain
            'engine.example.com/api/projects/site1/domains/site1.example.com' => Http::response(['data' => ['domain' => 'site1.example.com']]),
        ]);

        $domain = $this->toolCall($this->key(), 'domain_get', ['name' => 'site1', 'domain' => 'site1.example.com']);

        $this->assertSame(['domain' => 'site1.example.com'], $this->data($domain)['data'] ?? null);
    }

    /**
     * Suspending a project, the server metrics and a domain's Cloudflare CDN
     * are a paid edition's: Community has no tool and no route for them, and
     * a call gets the answer a paid edition's key gets for a tool it has not
     * got (`Tests\Pro\ClientArea\UserApiMcpRouterTest`).
     */
    public function test_the_paid_editions_tools_are_refused_with_the_paid_editions_answer(): void
    {
        $names = array_column(app(UserApiCatalogue::class)->mcp(), 'name');
        $administrator = ['project_suspend', 'project_unsuspend', 'metrics_latest', 'metrics_current', 'metrics_history', 'metrics_last_12_hours', 'metrics_last_5_minutes', 'metrics_last_hour', 'metrics_last_hour_averages'];
        $unknown = ['cdn_get', 'cdn_purge', 'cdn_security_level_set'];
        $key = $this->key();

        foreach ($administrator as $tool) {
            $this->assertNotContains($tool, $names);
            $result = $this->toolCall($key, $tool, ['name' => 'site1']);
            $this->assertTrue($result['isError'], $tool);
            $this->assertSame($tool.': '.McpToolCatalogue::ADMINISTRATOR, $this->text($result));
        }
        foreach ($unknown as $tool) {
            $this->assertNotContains($tool, $names);
            $result = $this->toolCall($key, $tool, ['name' => 'site1', 'domain' => 'site1.example.com']);
            $this->assertTrue($result['isError'], $tool);
            $this->assertStringContainsString("There is no tool {$tool}", $this->text($result));
        }

        $plain = $this->restKey();
        foreach ([
            ['PUT', '/api/projects/1/suspend'],
            ['PUT', '/api/projects/1/unsuspend'],
            ['GET', '/api/server/metrics/history'],
            ['GET', '/api/server/metrics/last-hour-averages'],
            ['GET', '/api/projects/1/domains/site1.example.com/cdn'],
            ['POST', '/api/projects/1/domains/site1.example.com/cdn/purge'],
            ['PUT', '/api/projects/1/domains/site1.example.com/cdn/security-level'],
        ] as [$method, $uri]) {
            $this->json($method, $uri, [], ['Authorization' => 'Bearer '.$plain])->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_every_engine_duplicate_names_a_panel_tool_and_is_none(): void
    {
        $catalogue = app(McpToolCatalogue::class);

        foreach ($catalogue->duplicates() as $engineTool => $panelTools) {
            $this->assertFalse($catalogue->has($engineTool), "{$engineTool} is not a panel tool.");
            $this->assertNotSame([], $panelTools);
            foreach ($panelTools as $panelTool) {
                $this->assertTrue($catalogue->has($panelTool), "{$engineTool} names the panel's {$panelTool}.");
            }
        }
    }

    public function test_a_file_comes_back_one_window_at_a_time_as_a_byte_range(): void
    {
        // Engine: core/app/Http/Controllers/User/FileController.php:759 -> download(), the file (a byte range of it)
        Http::fake(['engine.example.com/api/projects/site1/files/download*' => Http::response('hello ', 206, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Range' => 'bytes 0-5/11',
            'Content-Disposition' => 'attachment; filename="notes.txt"',
        ])]);

        $result = $this->toolCall($this->key(), 'file_download', ['name' => 'site1', 'path' => 'notes.txt', 'length' => 5]);

        $this->assertFalse($result['isError']);
        $this->assertSame([
            'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'size' => 11, 'offset' => 0, 'length' => 5,
            'next_offset' => 5, 'more' => true, 'encoding' => 'utf-8', 'content' => 'hello',
        ], $this->data($result));
        // `offset` and `length` are the tool's own: the Engine gets the window as a range, one byte past it.
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/projects/site1/files/download?path=notes.txt'
            && $request->header('Range') === ['bytes=0-5']);
    }

    public function test_an_empty_file_is_one_empty_window(): void
    {
        // An empty file has no byte 0, so the Engine answers the window's range with a 416 naming the size.
        // Engine: core/app/Http/Controllers/User/FileController.php:759 -> download(), a range of an empty file
        Http::fake(['engine.example.com/api/projects/site1/files/download*' => Http::response('', 416, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Range' => 'bytes */0',
            'Content-Disposition' => 'attachment; filename="empty.txt"',
        ])]);

        $result = $this->toolCall($this->key(), 'file_download', ['name' => 'site1', 'path' => 'empty.txt']);

        $this->assertFalse($result['isError']);
        $this->assertSame([
            'filename' => 'empty.txt', 'mime_type' => 'text/plain', 'size' => 0, 'offset' => 0, 'length' => 0,
            'next_offset' => null, 'more' => false, 'encoding' => 'utf-8', 'content' => '',
        ], $this->data($result));
    }

    public function test_a_416_inside_the_file_is_still_the_engines_refusal(): void
    {
        // Engine: core/app/Http/Controllers/User/FileController.php:759 -> download(), a range the file does not satisfy
        Http::fake(['engine.example.com/api/projects/site1/files/download*' => Http::response('', 416, ['Content-Range' => 'bytes */11'])]);

        $this->assertTrue($this->toolCall($this->key(), 'file_download', ['name' => 'site1', 'path' => 'notes.txt', 'offset' => 3])['isError']);
    }

    public function test_an_engine_that_sends_the_whole_file_is_read_from_the_offset_and_binary_comes_as_base64(): void
    {
        // Engine: core/app/Http/Controllers/User/FileController.php:759 -> download(), the whole file
        Http::fake(['engine.example.com/api/projects/site1/files/download*' => Http::response("hello \x00\x01\x02", 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => '9',
        ])]);

        $data = $this->data($this->toolCall($this->key(), 'file_download', ['name' => 'site1', 'path' => 'blob.bin', 'offset' => 6]));

        $this->assertSame([null, 9, 6, 3, null, false, 'base64', base64_encode("\x00\x01\x02")], [
            $data['filename'], $data['size'], $data['offset'], $data['length'], $data['next_offset'], $data['more'], $data['encoding'], $data['content'],
        ]);
    }

    /**
     * JSON-RPC 2.0: `params`, when sent, is an object; a string or a number
     * is an invalid request, not a request without params.
     */
    public function test_an_mcp_message_whose_params_are_not_an_object_is_an_invalid_request(): void
    {
        $key = $this->key();
        foreach (['"x"', '1', 'true'] as $params) {
            // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
            $this->call('POST', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$key, 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json'], '{"jsonrpc":"2.0","id":3,"method":"tools/list","params":'.$params.'}')
                ->assertStatus(400)
                // CA reads: src/frontend/client-area/src/views/account/settings/api/ApiActivityCell.vue:41 (new: the AI client reads the JSON-RPC answer)
                ->assertJsonPath('error.code', -32600)
                // CA reads: src/frontend/client-area/src/entities/api-access/token-api.ts:27 (new: the AI client reads the JSON-RPC answer)
                ->assertJsonPath('id', 3);
        }

        // An object, or no params at all, is answered as before.
        foreach (['{"jsonrpc":"2.0","id":4,"method":"ping","params":{}}', '{"jsonrpc":"2.0","id":5,"method":"ping"}'] as $body) {
            // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
            $answered = $this->call('POST', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$key, 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
            $this->assertNull($answered->json('error'));
            $this->assertSame([], $answered->json('result'));
        }
    }

    /**
     * A REST key of the owner; its plain text.
     *
     * @param  list<string>|null  $operations
     */
    private function restKey(?array $operations = null): string
    {
        return (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::REST, uniqid('CI '), $operations, null)['plain_text_token'];
    }

    /**
     * An MCP key of the owner; its plain text.
     *
     * @param  list<string>|null  $tools
     */
    private function key(?array $tools = null): string
    {
        return (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, uniqid('Claude '), $tools, null)['plain_text_token'];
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

    /**
     * @param  array<string, mixed>  $result
     */
    private function text(array $result): string
    {
        return (string) ($result['content'][0]['text'] ?? '');
    }

    /**
     * The `data` of a tool's answer.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function data(array $result): array
    {
        return (array) (json_decode($this->text($result), true)['data'] ?? []);
    }
}
