<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\WordPressService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Debug Mode off leaves no `WP_DEBUG_DISPLAY` or `WP_DEBUG_LOG` behind:
 *  - WP-CLI's `config list` answers a boolean constant as a JSON boolean (Engine
 *    Config::list passes it on), which must not be written back as the string '';
 *  - a second switch on keeps the constants the first one remembered.
 *
 * @see packages/client-area/src/views/instance/advanced/DeveloperSettings.vue
 */
class DebugModeBooleanConfigTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private ?User $owner = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    public function test_a_sites_own_false_display_setting_is_put_back_as_false(): void
    {
        $this->owner = User::factory()->create();
        $application = $this->application($this->owner);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => Http::response(['data' => ['constant' => 'WP_DEBUG', 'value' => 'true']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'WP_DEBUG', 'value' => false, 'type' => 'constant'],
                ['name' => 'WP_DEBUG_DISPLAY', 'value' => false, 'type' => 'constant'],
                ['name' => 'WP_DEBUG_LOG', 'value' => true, 'type' => 'constant'],
            ]]),
        ]);

        $this->switchDebugMode($application, true);
        $this->assertSame(['WP_DEBUG_DISPLAY' => 'false'], $application->fresh()?->debug_mode_restore);

        $this->switchDebugMode($application, false);
        $this->assertSame([['PUT', 'WP_DEBUG', 'false', true], ['PUT', 'WP_DEBUG_DISPLAY', 'false', true]], array_slice($this->configWrites(), 2));
    }

    public function test_a_second_switch_on_keeps_what_the_first_one_added(): void
    {
        $this->owner = User::factory()->create();
        $application = $this->application($this->owner);
        $added = false;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => function (Request $request) use (&$added) {
                $added = true;

                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
                return Http::response(['data' => ['constant' => 'WP_DEBUG', 'value' => 'true']]);
            },
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => function () use (&$added) {
                return Http::response(['data' => $added ? [
                    ['name' => 'WP_DEBUG', 'value' => true, 'type' => 'constant'],
                    ['name' => 'WP_DEBUG_DISPLAY', 'value' => false, 'type' => 'constant'],
                    ['name' => 'WP_DEBUG_LOG', 'value' => true, 'type' => 'constant'],
                ] : [['name' => 'DB_NAME', 'value' => 'wpsite_wp', 'type' => 'constant']]]);
            },
        ]);

        // Both requests loaded the project before either remembered anything;
        // the second reads the constants the first one wrote.
        $first = Application::query()->findOrFail($application->id);
        $second = Application::query()->findOrFail($application->id);
        $service = app(WordPressService::class);
        $service->setDebugMode($first, true);
        $service->setDebugMode($second, true);

        $this->assertSame(['WP_DEBUG_DISPLAY' => null, 'WP_DEBUG_LOG' => null], $application->fresh()?->debug_mode_restore);

        $this->switchDebugMode($application->fresh() ?? $application, false);
        $writes = $this->configWrites();
        $this->assertSame([['PUT', 'WP_DEBUG', 'false', true], ['DELETE', 'WP_DEBUG_DISPLAY', 'constant', null], ['DELETE', 'WP_DEBUG_LOG', 'constant', null]], array_slice($writes, -3));
    }

    private function switchDebugMode(Application $application, bool $status): void
    {
        $this->assertInstanceOf(User::class, $this->owner);
        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
        $this->actingAs($this->owner)->putJson("/api/projects/{$application->id}/wordpress/debug-mode", ['status' => $status])->assertOk();
    }

    /**
     * The wp-config writes sent so far: `[PUT, constant, value, raw]` or `[DELETE, constant, type, null]`.
     *
     * @return list<array{string, string, mixed, mixed}>
     */
    private function configWrites(): array
    {
        return collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => in_array($request->method(), ['PUT', 'DELETE'], true))
            ->map(fn ($request) => $request->method() === 'PUT'
                ? ['PUT', basename((string) parse_url($request->url(), PHP_URL_PATH)), $request['value'], $request['raw']]
                : ['DELETE', basename((string) parse_url($request->url(), PHP_URL_PATH)), $request['type'], null])
            ->values()->all();
    }
}
