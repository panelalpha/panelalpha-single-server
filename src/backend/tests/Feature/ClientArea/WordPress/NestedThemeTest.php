<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as EngineRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * WordPress names a theme unpacked one folder deeper than usual
 * `<folder>/<folder>`, and lists it so. The panel's theme routes and MCP tools
 * take that name; the Engine's theme routes take one path segment, so the
 * panel runs `wp theme <verb>` on the Engine's WP-CLI endpoint for it. A part
 * that is `.` or `..` is never taken.
 *
 * Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 (`POST wp/command`, the bare {exit_code, stdout, stderr}).
 */
final class NestedThemeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string THEME = 'mytheme/mytheme';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_a_nested_theme_is_deleted_through_wp_cli(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeThemeList();
        $this->fakeCommand(0);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:88
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/themes/".rawurlencode(self::THEME))
            ->assertOk();

        $this->assertCommandSent(['theme', 'delete', self::THEME]);
    }

    public function test_a_nested_theme_is_activated_through_wp_cli(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeCommand(0);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:78
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/themes/".self::THEME.'/activate')
            ->assertOk();

        $this->assertCommandSent(['theme', 'activate', self::THEME]);
    }

    public function test_a_nested_theme_update_is_queued_after_wp_cli_finds_it(): void
    {
        Queue::fake();
        [$user, $application] = $this->wordpressSite();
        $this->fakeCommand(0);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:83
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/themes/".self::THEME.'/update')
            ->assertStatus(202);

        $this->assertCommandSent(['theme', 'is-installed', self::THEME]);
        Queue::assertPushed(RunWordPressActionJob::class, static fn (RunWordPressActionJob $job): bool => $job->itemName === self::THEME);
    }

    public function test_wp_clis_refusal_of_a_nested_theme_is_a_422(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeCommand(1, "Error: The 'mytheme/mytheme' theme could not be found.");

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:78
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/themes/".self::THEME.'/activate')
            ->assertStatus(422)
            ->assertJsonPath('message', 'The theme mytheme/mytheme could not be found.');
    }

    public function test_the_screenshot_route_takes_a_nested_theme_and_leaves_the_search_alone(): void
    {
        $router = app(Router::class);

        $shot = $router->getRoutes()->match(Request::create('/api/projects/7/wordpress/themes/'.self::THEME.'/screenshot'));
        $alias = $router->getRoutes()->match(Request::create('/api/instances/7/wordpress/themes/'.self::THEME.'/screenshot'));
        $search = $router->getRoutes()->match(Request::create('/api/projects/7/wordpress/themes/new/search/screenshot'));

        $this->assertSame('client-area.projects.wordpress.themes.screenshot', $shot->getName());
        $this->assertSame(self::THEME, $shot->parameter('theme'));
        $this->assertSame('client-area.instances.wordpress.themes.screenshot', $alias->getName());
        $this->assertSame('client-area.projects.wordpress.themes.search', $search->getName());
    }

    public function test_a_theme_path_with_a_dot_part_matches_no_theme_route(): void
    {
        [$user, $application] = $this->wordpressSite();

        foreach (['../mytheme', 'mytheme/..', '.hidden/mytheme', 'a/b/c'] as $theme) {
            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:78
            $this->actingAs($user)
                ->putJson("/api/projects/{$application->id}/wordpress/themes/".rawurlencode($theme).'/activate')
                ->assertNotFound();
        }

        Http::assertNotSent(static fn (EngineRequest $request): bool => str_contains($request->url(), '/wp/'));
    }

    public function test_the_mcp_tool_activates_a_nested_theme_and_refuses_a_dot_part(): void
    {
        [$user] = $this->wordpressSite();
        $this->fakeCommand(0);
        $key = (string) app(UserApiTokens::class)->create($user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];

        $refused = $this->toolCall($key, 'wp_theme_activate', ['name' => 'wpsite', 'theme' => '../mytheme']);
        $this->assertTrue($refused['isError'] ?? null, (string) json_encode($refused));
        Http::assertNotSent(static fn (EngineRequest $request): bool => str_contains($request->url(), '/wp/command'));

        $activated = $this->toolCall($key, 'wp_theme_activate', ['name' => 'wpsite', 'theme' => self::THEME]);
        $this->assertFalse($activated['isError'] ?? false, (string) json_encode($activated));
        $this->assertCommandSent(['theme', 'activate', self::THEME]);
    }

    private function fakeThemeList(): void
    {
        $this->fakeEngineWordPressCore('wpsite');
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> WpThemeController::index (`wp theme list`)
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['data' => [
            ['name' => 'twentytwentyfive', 'status' => 'active'],
            ['name' => self::THEME, 'status' => 'inactive'],
        ]])]);
    }

    private function fakeCommand(int $exitCode, string $stderr = ''): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(), the bare {exit_code, stdout, stderr}
        Http::fake(['engine.example.com/api/projects/wpsite/wp/command*' => Http::response(['exit_code' => $exitCode, 'stdout' => '', 'stderr' => $stderr])]);
    }

    /**
     * @param  list<string>  $args
     */
    private function assertCommandSent(array $args): void
    {
        Http::assertSent(static fn (EngineRequest $request): bool => $request->method() === 'POST'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/projects/wpsite/wp/command')
            && ($request->data()['args'] ?? null) === $args);
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $key, string $tool, array $arguments): array
    {
        config(['sanctum.stateful' => []]);
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $this->app['auth']->forgetGuards();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }

    /**
     * @return array{User, Application}
     */
    private function wordpressSite(): array
    {
        $user = User::factory()->create();
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $this->app['auth']->forgetGuards();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return [$user, $application];
    }
}
