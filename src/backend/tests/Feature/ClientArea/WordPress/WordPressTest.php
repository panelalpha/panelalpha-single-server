<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Projects\WordPressService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The WordPress management reads and simple settings.
 * @see packages/client-area/src/views/instance/advanced/DeveloperSettings.vue, Security.vue
 * @see Engine core/routes/api.php:265-297 (wp/*)
 */
class WordPressTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** The owner of {@see self::debugModeSite()}'s project. */
    private ?User $debugUser = null;

    private function application(User $user): Application
    {
        $this->configureEngine();
// Engine: core/app/Http/Controllers/UserController.php:122
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index (`status=active`: idle)
        Http::fake(['engine.example.com/api/tasks?*' => Http::response(['data' => []])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        // WordPress endpoints require a detected WordPress project.
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    /**
     * The Engine of `wpsite` for the theme screenshots: its main domain and
     * the files `files/download` finds (path => bytes); any other path is
     * the Engine's `Invalid path` 404.
     *
     * @param  array<string, string>  $files
     * @param  array<string, mixed>  $mainDetails
     */
    private function fakeScreenshotEngine(array $files, array $mainDetails = ['document_root' => '/wpsite.example.com/public_html']): void
    {
        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($files, $mainDetails) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/projects/wpsite/domains')) {
                // Engine: core/app/Http/Controllers/User/DomainController.php:46
                return Http::response(['data' => [['id' => 1, 'domain' => 'wpsite.example.com', 'type' => 'main', 'details' => $mainDetails]]]);
            }
            if (str_ends_with($path, '/projects/wpsite/files/download')) {
                $file = $files[(string) $request['path']] ?? null;
                if ($file === null) {
                    // Engine: core/app/Http/Controllers/User/FileController.php:531-536 (a missing file: 404 `Invalid path`)
                    return Http::response(['message' => 'Invalid path'], 404);
                }
                $type = str_ends_with((string) $request['path'], '.jpg') ? 'image/jpeg' : 'image/png';

                // Engine: core/app/Http/Controllers/User/FileController.php:514-560 (the file's bytes)
                return Http::response($file, 200, ['Content-Type' => $type]);
            }

            throw new \RuntimeException('Unexpected Engine call: '.$path);
        });
    }

    public function test_theme_screenshot_serves_the_engine_image(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeScreenshotEngine(['wpsite.example.com/public_html/wp-content/themes/twentytwentyfour/screenshot.png' => 'png-bytes']);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:93 (the CA builds the theme `<img>` src by hand)
        $this->actingAs($user)
            ->get("/api/projects/{$application->id}/wordpress/themes/twentytwentyfour/screenshot")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertContent('png-bytes');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'files/download')
            && $r['path'] === 'wpsite.example.com/public_html/wp-content/themes/twentytwentyfour/screenshot.png');
    }

    /**
     * A Themes page asks for one screenshot per card. Each is
     * the download alone – no `files/exists`, a `docker compose exec` on the
     * Engine – and the page's cards share one document root lookup.
     */
    public function test_theme_screenshots_ask_no_existence_check_and_share_the_document_root(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $root = 'wpsite.example.com/public_html/wp-content/themes/';
        $this->fakeScreenshotEngine([
            $root.'twentytwentyfive/screenshot.png' => 'png-1',
            $root.'twentytwentyfour/screenshot.png' => 'png-2',
            $root.'twentytwentythree/screenshot.png' => 'png-3',
        ]);

        foreach (['twentytwentyfive' => 'png-1', 'twentytwentyfour' => 'png-2', 'twentytwentythree' => 'png-3'] as $theme => $bytes) {
            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:93 (the CA builds the theme `<img>` src by hand)
            $this->actingAs($user)
                ->get("/api/projects/{$application->id}/wordpress/themes/{$theme}/screenshot")
                ->assertOk()
                ->assertContent($bytes);
        }

        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'files/exists'));
        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/domains')));
        $this->assertCount(3, Http::recorded(fn ($r) => str_contains($r->url(), 'files/download')));
    }

    /**
     * A server that serves the site from the home itself names the document
     * root `/`: the theme is read from the home, not from `{domain}/public_html`.
     */
    public function test_theme_screenshot_of_a_site_served_from_the_home_is_read_there(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeScreenshotEngine(['wp-content/themes/twentytwentyfour/screenshot.png' => 'png-bytes'], ['document_root' => '/']);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:93 (the CA builds the theme `<img>` src by hand)
        $this->actingAs($user)
            ->get("/api/projects/{$application->id}/wordpress/themes/twentytwentyfour/screenshot")
            ->assertOk()
            ->assertContent('png-bytes');
    }

    public function test_theme_screenshot_falls_back_to_the_jpg(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeScreenshotEngine(['wpsite.example.com/public_html/wp-content/themes/astra/screenshot.jpg' => 'jpg-bytes']);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:93 (the CA builds the theme `<img>` src by hand)
        $this->actingAs($user)
            ->get("/api/projects/{$application->id}/wordpress/themes/astra/screenshot")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertContent('jpg-bytes');
    }

    public function test_theme_screenshot_falls_back_to_a_placeholder(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeScreenshotEngine([], []);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:93 (the CA builds the theme `<img>` src by hand)
        $this->actingAs($user)
            ->get("/api/projects/{$application->id}/wordpress/themes/twentytwentyfour/screenshot")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/gif');

        // No document root on the main domain: the domain's public_html.
        Http::assertSent(fn ($r) => str_contains($r->url(), 'files/download')
            && $r['path'] === 'wpsite.example.com/public_html/wp-content/themes/twentytwentyfour/screenshot.jpg');
    }

    public function test_theme_screenshot_answers_the_placeholder_when_the_engine_fails(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46
            'engine.example.com/api/projects/wpsite/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'wpsite.example.com', 'type' => 'main', 'details' => []],
            ]]),
            // Engine: core/app/Http/Controllers/User/FileController.php:514
            'engine.example.com/api/projects/wpsite/files/download*' => Http::response(['message' => 'Server Error'], 500),
        ]);

        // An Engine failure is reported and answers the placeholder, never a 500;
        // the jpg is not tried after a failure that is not a missing file.
        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:93 (the CA builds the theme `<img>` src by hand)
        $this->actingAs($user)
            ->get("/api/projects/{$application->id}/wordpress/themes/twentytwentyfour/screenshot")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/gif');
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), 'files/download')));
    }

    public function test_updates_reads_core_and_core_updates_only(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Most specific first (Laravel matches stubs in order).
            // The Engine `core/updates` answer is a list.
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:112
            'engine.example.com/api/projects/wpsite/wp/core/updates*' => Http::response(['data' => [
                ['version' => '6.6', 'update_type' => 'minor', 'package_url' => 'https://x'],
            ]]),
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '6.5', 'state' => 'installed']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:20
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:175 (`{wp_version, available_updates}`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/updates")
            ->assertOk()
            ->assertJsonPath('data.wp_version', '6.5')
            ->assertJsonPath('data.available_updates.0', '6.6');

        // The route answers core status + core updates only; the plugin and
        // theme lists are their own routes and must not be read here.
        Http::assertSent(fn ($r) => $r->method() === 'GET'
            && str_contains($r->url(), '/wp/core?')
            && ($r['skip_plugins'] ?? null) == 1);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/plugins') || str_contains($r->url(), '/wp/themes'));
    }

    public function test_updates_answers_not_installed_without_the_core_update_check(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:112
            'engine.example.com/api/projects/wpsite/wp/core/updates*' => Http::response(['data' => [
                ['version' => '6.6', 'update_type' => 'minor', 'package_url' => 'https://x'],
            ]]),
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 (core files, no wp-config.php)
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => false, 'version' => '6.7.1', 'state' => 'no_config']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:20
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:175 (`{wp_version, available_updates}`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/updates")
            ->assertOk()
            ->assertJsonPath('data.wp_version', null)
            ->assertJsonPath('data.available_updates', []);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/core/updates'));
    }

    public function test_updates_keeps_a_site_whose_database_is_down(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:112
            'engine.example.com/api/projects/wpsite/wp/core/updates*' => Http::response(['data' => [['version' => '6.6']]]),
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => false, 'version' => '6.5', 'state' => 'db_unreachable']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:20
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:175 (`{wp_version, available_updates}`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/updates")
            ->assertOk()
            ->assertJsonPath('data.wp_version', '6.5')
            ->assertJsonPath('data.available_updates', []);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/core/updates'));
    }

    public function test_updates_reads_a_database_down_site_on_an_engine_without_a_state(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:112
            'engine.example.com/api/projects/wpsite/wp/core/updates*' => Http::response(['data' => [['version' => '6.6']]]),
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 (an older Engine)
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => false, 'version' => '6.5']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:20
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:175 (`{wp_version, available_updates}`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/updates")
            ->assertOk()
            ->assertJsonPath('data.wp_version', '6.5')
            ->assertJsonPath('data.available_updates', []);
    }

    /**
     * Every WordPress read passes `skip_plugins=1` so one broken plugin cannot
     * turn a listing into a 422. `core()` defaults to it; the single-row `plugin()` read is used by
     * the action job's notification row.
     */
    #[DataProvider('wordpressReads')]
    public function test_every_wordpress_read_skips_broken_plugins(string $read): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 (representative wp/* read)
        Http::fake(['*' => Http::response(['data' => []])]);

        $api = new WordPressApi(new EngineClient(
            new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token'),
        ));

        match ($read) {
            'core' => $api->core($application->engineProject()),
            'core updates' => $api->coreUpdates($application->engineProject()),
            'maintenance' => $api->maintenance($application->engineProject()),
            'config' => $api->config($application->engineProject()),
            'auto-update' => $api->autoUpdate($application->engineProject()),
            'option' => $api->option($application->engineProject(), 'blogname'),
            'plugins' => $api->plugins($application->engineProject()),
            'plugin' => $api->plugin($application->engineProject(), 'akismet/akismet.php'),
            'plugin search' => $api->searchPlugins($application->engineProject(), 'akismet'),
            'themes' => $api->themes($application->engineProject()),
            'theme search' => $api->searchThemes($application->engineProject(), 'twentytwenty'),
            'users' => $api->users($application->engineProject()),
            default => $this->fail("Unknown WordPress read {$read}"),
        };

        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && ($request['skip_plugins'] ?? null) == 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function wordpressReads(): array
    {
        return [
            'core' => ['core'],
            'core updates' => ['core updates'],
            'maintenance' => ['maintenance'],
            'config' => ['config'],
            'auto-update' => ['auto-update'],
            'option' => ['option'],
            'plugins' => ['plugins'],
            'plugin' => ['plugin'],
            'plugin search' => ['plugin search'],
            'themes' => ['themes'],
            'theme search' => ['theme search'],
            'users' => ['users'],
        ];
    }

    public function test_maintenance_mode_get_and_set(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
        Http::fake([
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '6.5', 'state' => 'installed']]),
// Engine: core/app/Http/Controllers/User/Wp/WpMaintenanceController.php:60
            'engine.example.com/api/projects/wpsite/wp/maintenance*' => Http::response(['data' => ['enabled' => false]]),
        ]);

        // The CA reads the top-level `{status: bool}` (DeveloperSettings.vue).
        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:18
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue:8
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/maintenance-mode")
            ->assertOk()
            ->assertJsonPath('status', false);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/maintenance-mode", ['status' => true])
            ->assertOk();

        Http::assertSent(fn ($r) => $r->method() === 'PUT' && ($r['enabled'] ?? null) === true);
    }

    public function test_maintenance_mode_is_off_without_an_install(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => false, 'version' => null, 'state' => 'no_core']]),
// Engine: core/app/Http/Controllers/User/Wp/WpMaintenanceController.php:60
            'engine.example.com/api/projects/wpsite/wp/maintenance*' => Http::response(['data' => ['enabled' => true]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:18
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue:8
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/maintenance-mode")
            ->assertOk()
            ->assertJsonPath('status', false);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/maintenance'));
    }

    /**
     * @param  array<string, mixed>  $core
     */
    #[DataProvider('coresWithoutAReadableDatabase')]
    public function test_maintenance_mode_is_off_when_the_database_cannot_be_read(array $core): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => $core]),
// Engine: core/app/Http/Controllers/User/Wp/WpMaintenanceController.php:60 (the wp-cli answer)
            'engine.example.com/api/projects/wpsite/wp/maintenance*' => Http::response([
                'message' => 'Error: Error establishing a database connection.',
                'errors' => ['engine' => ['Error: Error establishing a database connection.']],
            ], 422),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:18
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue:8
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/maintenance-mode")
            ->assertOk()
            ->assertJsonPath('status', false);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/maintenance'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function coresWithoutAReadableDatabase(): array
    {
        return [
            'the database is unreachable' => [['installed' => false, 'version' => '7.1.4', 'state' => 'db_unreachable']],
            'wp-config.php is missing' => [['installed' => false, 'version' => '7.1.4', 'state' => 'no_config']],
        ];
    }

    public function test_debug_mode_reads_wp_config(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: `GET wp/config?type=all&skip_plugins=1` → `{data:[{name,value,type}]}`
        // (core/app/Http/Controllers/User/Wp/WpConfigController.php:67 → Config::list).
        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '6.5', 'state' => 'installed']]),
// Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'WP_DEBUG', 'value' => 'true', 'type' => 'constant'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:18
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue:8
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/debug-mode")
            ->assertOk()
            ->assertJsonPath('status', true);
    }

    public function test_debug_mode_stringifies_a_boolean_wp_config_value(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The Engine can answer a raw boolean; `Payload::string(true)` is the
        // accepted cast difference `'1'`, which `WP_DEBUG` still reads as on.
        // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67 → Config::list
        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '6.5', 'state' => 'installed']]),
// Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'WP_DEBUG', 'value' => true, 'type' => 'constant'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:18
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue:8
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/debug-mode")
            ->assertOk()
            ->assertJsonPath('status', true);
    }

    public function test_debug_mode_is_false_when_wp_debug_is_undefined(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // A real `config list` answer without WP_DEBUG must not 422.
        // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67 → Config::list,
        // `{data:[{name,value,type}]}`.
        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '6.5', 'state' => 'installed']]),
// Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'DB_NAME', 'value' => 'wpsite_wp', 'type' => 'constant'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:18
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue:8
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/debug-mode")
            ->assertOk()
            ->assertJsonPath('status', false);
    }

    public function test_debug_mode_is_off_without_an_install(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => false, 'version' => '6.7.1', 'state' => 'no_config']]),
// Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'WP_DEBUG', 'value' => 'true', 'type' => 'constant'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:18
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue:8
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/debug-mode")
            ->assertOk()
            ->assertJsonPath('status', false);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/config'));
    }

    public function test_search_engine_indexing_maps_blog_public(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

// Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
        Http::fake(['engine.example.com/api/projects/wpsite/wp/options/blog_public*' => Http::response(['data' => ['value' => '0']])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:33
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:33 (`response.data.disabled`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/search-engine-indexing")
            ->assertOk()
            ->assertJsonPath('disabled', true);
    }

    public function test_search_engine_indexing_reports_a_malformed_option_body(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The Engine answers `{option, value}`; a 200 without the value is a
        // malformed answer and must not read as "indexing disabled".
        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:33 (reads response.data.disabled; .catch shows the error alert)
        // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:106 -> {data:{option,value}}
        Http::fake(['engine.example.com/api/projects/wpsite/wp/options/blog_public*' => Http::response(['data' => ['option' => 'blog_public']])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:33
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/search-engine-indexing")
            ->assertStatus(502);
    }

    public function test_search_engine_indexing_reports_a_non_string_option_value(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The Engine's `value` is a string; a non-string is malformed and must
        // not be compared against '1'.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:33 (reads response.data.disabled)
        // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:106 -> {data:{option,value}}
        Http::fake(['engine.example.com/api/projects/wpsite/wp/options/blog_public*' => Http::response(['data' => ['option' => 'blog_public', 'value' => 1]])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:33
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/search-engine-indexing")
            ->assertStatus(502);
    }

    public function test_set_search_engine_indexing_writes_the_blog_public_option(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:158 → WpOptionController::update,
        // `{data:{option,value}}`.
        Http::fake(['engine.example.com/api/projects/wpsite/wp/options/blog_public*' => Http::response(['data' => ['option' => 'blog_public', 'value' => '1']])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:39 (`{status}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/search-engine-indexing", ['status' => true])
            ->assertOk();

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:39 (`{status:false}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/search-engine-indexing", ['status' => false])
            ->assertOk();

        // The CA's `status` maps to the Engine option's `value` ('1'/'0').
        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && str_contains($r->url(), '/wp/options/blog_public')
            && ($r['value'] ?? null) === '1');
        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && str_contains($r->url(), '/wp/options/blog_public')
            && ($r['value'] ?? null) === '0');
    }

    /**
     * `disabled` is the inverse of `status`: the read names both and the write takes both, so a value read and sent
     * back never flips indexing.
     */
    public function test_search_engine_indexing_reads_and_writes_the_same_fields(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104 (read) and :158 (update), `{data:{option,value}}`
        Http::fake(['engine.example.com/api/projects/wpsite/wp/options/blog_public*' => Http::response(['data' => ['option' => 'blog_public', 'value' => '0']])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:33
        $read = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/search-engine-indexing")
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:34 (`disabled`)
            ->assertExactJson(['disabled' => true, 'status' => false]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:39 (the read's own body sent back; the CA sends `{status}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/search-engine-indexing", ['disabled' => $read->json('disabled')])
            ->assertOk();
        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:39 (`{disabled:false}` turns indexing on; the CA sends `{status}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/search-engine-indexing", ['disabled' => false])
            ->assertOk();
        // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:39 (neither field)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/search-engine-indexing", [])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:50 (errors group loop)
            ->assertJsonValidationErrors(['status', 'disabled']);

        $values = Http::recorded(fn ($r): bool => $r->method() === 'PUT' && str_contains($r->url(), '/wp/options/blog_public'))
            ->map(fn (array $pair) => $pair[0]['value'] ?? null)
            ->values()
            ->all();
        $this->assertSame(['0', '1'], $values, 'disabled: true keeps indexing off, disabled: false turns it on');
    }

    public function test_set_site_name_and_clear_cache(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:158
            'engine.example.com/api/projects/wpsite/wp/options/blogname*' => Http::response(['data' => ['value' => 'My Shop']]),
// Engine: core/app/Http/Controllers/User/Wp/WpCacheController.php:61
            'engine.example.com/api/projects/wpsite/wp/cache/flush*' => Http::response(null, 204),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/site-name", ['name' => 'My Shop'])
            ->assertOk();

        $this->assertSame('My Shop', $application->fresh()->name);

        // CA: src/frontend/client-area/src/views/projects/instances.api.ts:88
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/clear-cache")
            ->assertOk();

        Http::assertSent(fn ($r) => str_contains($r->url(), '/wp/options/blogname') && $r['value'] === 'My Shop');
    }

    public function test_a_site_name_with_markup_is_refused_and_a_lone_angle_bracket_is_kept(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $before = $application->name;

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:158
            'engine.example.com/api/projects/wpsite/wp/options/blogname*' => Http::response(['data' => ['value' => 'A < B']]),
        ]);

        // `<script>alert(1)</script>` became the project name and WordPress's blogname: pages
        // escape it, but the browser tab and the project heading showed the raw markup.
        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/site-name", ['name' => '<script>alert(1)</script>'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:255 (the alert shows the field's message)
            ->assertJsonValidationErrors(['name' => 'The site name cannot contain HTML tags.']);

        $this->assertSame($before, $application->fresh()->name);
        Http::assertNothingSent();

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/site-name", ['name' => 'A < B'])
            ->assertOk();

        $this->assertSame('A < B', $application->fresh()->name);
    }

    /**
     * The rename works for a project that is not WordPress: only the panel
     * `name` changes, no Engine request is made and `site_name` is untouched.
     */
    public function test_set_site_name_on_a_custom_project_changes_only_the_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->update(['type' => Application::TYPE_CUSTOM, 'site_name' => 'Old Site']);
        Http::fake();

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $response = $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/site-name", ['name' => 'My Shop'])
            ->assertOk();
        $this->assertTrue($response->json('success'));

        $fresh = $application->fresh();
        $this->assertSame('My Shop', $fresh->name);
        $this->assertSame('Old Site', $fresh->site_name);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/options/blogname'));

        // Another WordPress-only route still refuses a project that is not WordPress.
        // CA: src/frontend/client-area/src/views/projects/instances.api.ts:88
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/clear-cache")
            ->assertStatus(422);
    }

    public function test_set_site_name_on_an_untyped_project_changes_only_the_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->update(['type' => null, 'site_name' => 'Old Site']);
        Http::fake();

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $response = $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/site-name", ['name' => 'My Shop'])
            ->assertOk();
        $this->assertTrue($response->json('success'));

        $fresh = $application->fresh();
        $this->assertSame('My Shop', $fresh->name);
        $this->assertSame('Old Site', $fresh->site_name);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/options/blogname'));
    }

    public function test_installation_details_collects_db_config_and_version(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // The installation directory is the main domain's document root, a
            // domain detail – not a project one.
// Engine: core/app/Http/Controllers/User/DomainController.php:46
            'engine.example.com/api/projects/wpsite/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'wpsite.example.com', 'type' => 'main', 'details' => [
                    'document_root' => '/wpsite.example.com/public_html',
                ]],
            ]]),
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['version' => '6.5']]),
// Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            'engine.example.com/api/projects/wpsite/wp/options/blogname*' => Http::response(['data' => ['value' => 'My Shop']]),
            // One `GET wp/config` list, `type=all`.
// Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'DB_NAME', 'value' => 'wpsite_wp', 'type' => 'constant'],
                ['name' => 'DB_USER', 'value' => 'wpsite_wp', 'type' => 'variable'],
                ['name' => 'DB_PASSWORD', 'value' => 'secret', 'type' => 'constant'],
                ['name' => 'DB_HOST', 'value' => 'db', 'type' => 'constant'],
                ['name' => 'WP_DEBUG', 'value' => 'false', 'type' => 'constant'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:17
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/installation-details.ts:3,24,30,36,42
        // (`directory`, `database_name`, `database_user`, `database_password`, `database_host`)
        $response = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/installation-details")
            ->assertOk()
            ->assertJsonPath('data.directory', '/wpsite.example.com/public_html')
            ->assertJsonPath('data.database_name', 'wpsite_wp')
            // The login and the password are masked; only POST .../secrets/reveal answers them.
            ->assertJsonPath('data.database_user', \PanelAlpha\ClientArea\Projects\ProjectSecrets::MASK)
            ->assertJsonPath('data.database_password', \PanelAlpha\ClientArea\Projects\ProjectSecrets::MASK)
            ->assertJsonPath('data.database_host', 'db');

        // Inert old-panel shape: the v1 payload still carries `version`,
        // `site_name` and `debug`, but the committed CA card does not read them,
        // so they are not asserted here.

        // Exactly one `GET wp/config` and one `GET wp/core` – both with
        // skip_plugins.
        $configCalls = 0;
        $coreCalls = 0;
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), '/wp/config')) {
                $configCalls++;
                $this->assertSame(1, (int) ($request['skip_plugins'] ?? 0));
            }
            if (str_contains($request->url(), '/wp/core')) {
                $coreCalls++;
                $this->assertSame(1, (int) ($request['skip_plugins'] ?? 0));
            }
        }
        $this->assertSame(1, $configCalls);
        $this->assertSame(1, $coreCalls);
    }

    public function test_installation_details_without_the_engines_domain_list(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list (a WP Cloud server refuses it)
            'engine.example.com/api/projects/wpsite/domains' => Http::response(['message' => 'Not available on WP Cloud servers.'], 422),
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '7.1.4', 'state' => 'installed']]),
// Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            'engine.example.com/api/projects/wpsite/wp/options/blogname*' => Http::response(['data' => ['value' => 'My Shop']]),
// Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'DB_NAME', 'value' => 'wpsite_wp', 'type' => 'constant'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:17
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/installation-details.ts:3,24,30,36,42
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/installation-details")
            ->assertOk()
            ->assertJsonPath('data.directory', null)
            ->assertJsonPath('data.version', '7.1.4')
            ->assertJsonPath('data.database_name', 'wpsite_wp');
    }

    public function test_installation_details_without_a_wp_config_answers_no_failed_read(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // The directory is the main domain's document root, a domain detail.
// Engine: core/app/Http/Controllers/User/DomainController.php:46
            'engine.example.com/api/projects/wpsite/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'wpsite.example.com', 'type' => 'main', 'details' => [
                    'document_root' => '/wpsite.example.com/public_html',
                ]],
            ]]),
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => false, 'version' => '7.1.4', 'state' => 'no_config']]),
// Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67 (the wp-cli answer)
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response([
                'message' => "Error: 'wp-config.php' not found.\nEither create one manually or use `wp config create`.",
                'errors' => ['engine' => ["Error: 'wp-config.php' not found."]],
            ], 422),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:17
        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:17,24,30,36,42
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/installation-details")
            ->assertOk()
            ->assertJsonPath('data.version', '7.1.4')
            ->assertJsonPath('data.directory', '/wpsite.example.com/public_html')
            ->assertJsonPath('data.database_name', null)
            ->assertJsonPath('data.database_user', null)
            ->assertJsonPath('data.database_password', null)
            ->assertJsonPath('data.database_host', null)
            ->assertJsonPath('data.debug', 'Off');

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/config'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/options'));
    }

    /**
     * With the database down the wp-config.php list still reads (it does not
     * load WordPress), so the card keeps its settings; the site name's `wp
     * option get` needs the database and is skipped instead of answering its
     * wp-cli text as a 422.
     */
    public function test_installation_details_reads_wp_config_with_the_database_unreachable(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/DomainController.php:46
            'engine.example.com/api/projects/wpsite/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'wpsite.example.com', 'type' => 'main', 'details' => [
                    'document_root' => '/wpsite.example.com/public_html',
                ]],
            ]]),
// Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => false, 'version' => '7.1.4', 'state' => 'db_unreachable']]),
// Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'DB_NAME', 'value' => 'wpsite_wp', 'type' => 'constant'],
                ['name' => 'DB_USER', 'value' => 'wpsite_wp', 'type' => 'variable'],
                ['name' => 'DB_PASSWORD', 'value' => 'secret', 'type' => 'constant'],
                ['name' => 'DB_HOST', 'value' => TestNetwork::LOOPBACK.':39', 'type' => 'constant'],
            ]]),
// Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104 (the wp-cli answer)
            'engine.example.com/api/projects/wpsite/wp/options/blogname*' => Http::response([
                'message' => 'Error: Error establishing a database connection.',
                'errors' => ['engine' => ['Error: Error establishing a database connection.']],
            ], 422),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:17
        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:17,24,30,36,42
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/installation-details")
            ->assertOk()
            ->assertJsonPath('data.version', '7.1.4')
            ->assertJsonPath('data.site_name', null)
            ->assertJsonPath('data.database_name', 'wpsite_wp')
            ->assertJsonPath('data.database_user', \PanelAlpha\ClientArea\Projects\ProjectSecrets::MASK)
            ->assertJsonPath('data.database_host', TestNetwork::LOOPBACK.':39');

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/options'));
    }

    public function test_debug_put_sends_the_constant_type(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => Http::response(['data' => ['constant' => 'WP_DEBUG', 'value' => 'true']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [['name' => 'DB_NAME', 'value' => 'wpsite_wp', 'type' => 'constant']]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/debug-mode", ['status' => true])
            ->assertOk();

        // Engine `type` is constant|variable|all (not `boolean`).
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/wp/config/WP_DEBUG') && $r['value'] === 'true' && $r['type'] === 'constant');
    }

    /**
     * WP_DEBUG alone shows errors to visitors (a Site Health critical) and logs
     * nothing. Debug Mode on hides them and logs them to wp-content/debug.log.
     */
    public function test_debug_mode_on_hides_errors_and_logs_them_and_off_removes_what_it_added(): void
    {
        $application = $this->debugModeSite([['name' => 'DB_NAME', 'value' => 'wpsite_wp', 'type' => 'constant']]);

        $this->switchDebugMode($application, true);
        $this->assertSame([['PUT', 'WP_DEBUG_DISPLAY', 'false'], ['PUT', 'WP_DEBUG_LOG', 'true'], ['PUT', 'WP_DEBUG', 'true']], $this->configWrites());
        $this->assertSame(['WP_DEBUG_DISPLAY' => null, 'WP_DEBUG_LOG' => null], $application->fresh()?->debug_mode_restore);

        $this->switchDebugMode($application, false);
        $this->assertSame([['PUT', 'WP_DEBUG', 'false'], ['DELETE', 'WP_DEBUG_DISPLAY', 'constant'], ['DELETE', 'WP_DEBUG_LOG', 'constant']], array_slice($this->configWrites(), 3));
        $this->assertNull($application->fresh()?->debug_mode_restore);
    }

    /**
     * A site's own WP_DEBUG_LOG (a path of its own) is never touched, and its
     * own WP_DEBUG_DISPLAY gets its value back when Debug Mode goes off.
     */
    public function test_debug_mode_keeps_the_sites_own_log_and_restores_its_display_setting(): void
    {
        $application = $this->debugModeSite([
            ['name' => 'WP_DEBUG_DISPLAY', 'value' => 'true', 'type' => 'constant'],
            ['name' => 'WP_DEBUG_LOG', 'value' => '/home/wpsite/logs/wp-debug.log', 'type' => 'constant'],
        ]);

        $this->switchDebugMode($application, true);
        // On twice: the first switch's earlier values are the ones kept.
        $this->switchDebugMode($application, true);
        $this->assertSame([['PUT', 'WP_DEBUG_DISPLAY', 'false'], ['PUT', 'WP_DEBUG', 'true'], ['PUT', 'WP_DEBUG_DISPLAY', 'false'], ['PUT', 'WP_DEBUG', 'true']], $this->configWrites());

        $this->switchDebugMode($application, false);
        $this->assertSame([['PUT', 'WP_DEBUG', 'false'], ['PUT', 'WP_DEBUG_DISPLAY', 'true']], array_slice($this->configWrites(), 4));
        $display = collect(Http::recorded())->map(fn ($pair) => $pair[0])->last(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/wp/config/WP_DEBUG_DISPLAY'));
        $this->assertTrue($display['raw']);
    }

    /**
     * A project switched on before the panel remembered its changes: the pair
     * the panel wrote (WP_DEBUG_LOG true, WP_DEBUG_DISPLAY false) gives it away,
     * and its WP_DEBUG_LOG is removed.
     */
    public function test_debug_mode_off_removes_the_log_an_earlier_switch_on_added(): void
    {
        $application = $this->debugModeSite([
            ['name' => 'WP_DEBUG', 'value' => 'true', 'type' => 'constant'],
            ['name' => 'WP_DEBUG_DISPLAY', 'value' => 'false', 'type' => 'constant'],
            ['name' => 'WP_DEBUG_LOG', 'value' => 'true', 'type' => 'constant'],
        ]);

        $this->switchDebugMode($application, false);

        $this->assertSame([['PUT', 'WP_DEBUG', 'false'], ['DELETE', 'WP_DEBUG_LOG', 'constant']], $this->configWrites());
    }

    /**
     * A second removal of WP_DEBUG_LOG is WP-CLI's 422, so only the switch off
     * that takes the remembered changes puts them back; a parallel one only
     * sets WP_DEBUG false.
     */
    public function test_a_parallel_switch_off_does_not_remove_the_constants_a_second_time(): void
    {
        $application = $this->debugModeSite([['name' => 'DB_NAME', 'value' => 'wpsite_wp', 'type' => 'constant']]);
        $this->switchDebugMode($application, true);

        // Both requests loaded the project before either had put the changes back.
        $first = Application::query()->findOrFail($application->id);
        $second = Application::query()->findOrFail($application->id);
        $service = app(\PanelAlpha\ClientArea\Projects\WordPressService::class);
        $service->setDebugMode($first, false);
        $service->setDebugMode($second, false);

        $this->assertSame([
            ['PUT', 'WP_DEBUG', 'false'], ['DELETE', 'WP_DEBUG_DISPLAY', 'constant'], ['DELETE', 'WP_DEBUG_LOG', 'constant'],
            ['PUT', 'WP_DEBUG', 'false'],
        ], array_slice($this->configWrites(), 3));
        $this->assertNull($application->fresh()?->debug_mode_restore);
    }

    /**
     * A switch off the Engine fails half way keeps what it did not put back,
     * so the next switch off finishes it.
     */
    public function test_a_failed_switch_off_remembers_what_it_did_not_put_back(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['debug_mode_restore' => ['WP_DEBUG_DISPLAY' => null, 'WP_DEBUG_LOG' => null]])->save();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:309 (the wp-cli answer)
            'engine.example.com/api/projects/wpsite/wp/config/WP_DEBUG_LOG*' => Http::response(['message' => 'Error: busy.', 'errors' => ['engine' => ['Error: busy.']]], 422),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => Http::response(['data' => ['constant' => 'WP_DEBUG', 'value' => 'false']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
        $response = $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/debug-mode", ['status' => false]);

        $this->assertGreaterThanOrEqual(400, $response->status());
        $this->assertSame(['WP_DEBUG_LOG' => null], $application->fresh()?->debug_mode_restore);
    }

    /**
     * @param  list<array{name: string, value: string, type: string}>  $config  the wp-config list the Engine answers
     */
    private function debugModeSite(array $config): Application
    {
        $this->debugUser = User::factory()->create();
        $application = $this->application($this->debugUser);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => Http::response(['data' => ['constant' => 'WP_DEBUG', 'value' => 'true']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => $config]),
        ]);

        return $application;
    }

    private function switchDebugMode(Application $application, bool $status): void
    {
        $this->assertInstanceOf(User::class, $this->debugUser);
        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
        $this->actingAs($this->debugUser)->putJson("/api/projects/{$application->id}/wordpress/debug-mode", ['status' => $status])->assertOk();
    }

    /**
     * The wp-config writes sent so far: `[PUT, constant, value]` or `[DELETE, constant, type]`.
     *
     * @return list<array{string, string, mixed}>
     */
    private function configWrites(): array
    {
        return collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => in_array($request->method(), ['PUT', 'DELETE'], true))
            ->map(fn ($request) => [$request->method(), basename(parse_url($request->url(), PHP_URL_PATH)), $request->method() === 'PUT' ? $request['value'] : $request['type']])
            ->values()->all();
    }

    public function test_auto_update_writes_only_the_changed_field(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => function ($request) {
                if ($request->method() === 'GET') {
// Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:83
                    return Http::response(['data' => ['core' => 'off', 'plugins' => 'on', 'themes' => 'on']]);
                }

// Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:134
                return Http::response(['data' => ['core' => 'on']]);
            },
        ]);

        // CA AutoUpdates.vue sends all three; only core changed (off -> on).
        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:40 (`{auto_update, auto_update_plugins, auto_update_themes}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/auto-update", [
                'auto_update' => 1,
                'auto_update_plugins' => 1,
                'auto_update_themes' => 1,
            ])
            ->assertOk();

        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && ($r['core'] ?? null) === 'on'
            && ! array_key_exists('plugins', $r->data())
            && ! array_key_exists('themes', $r->data()));
    }

    /**
     * A boolean would pass `integer` and `in:0,1,2` and read as 0 (updates off),
     * so it is refused on its field.
     */
    public function test_auto_update_refuses_a_boolean_and_writes_nothing(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => function ($request) {
                if ($request->method() === 'GET') {
// Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:83
                    return Http::response(['data' => ['core' => 'on', 'plugins' => 'on', 'themes' => 'on']]);
                }

// Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:134
                return Http::response(['data' => ['core' => 'off']]);
            },
        ]);

        foreach ([['auto_update' => true, 'auto_update_plugins' => 1, 'auto_update_themes' => 1, 'field' => 'auto_update'], ['auto_update' => 2, 'auto_update_plugins' => true, 'auto_update_themes' => 1, 'field' => 'auto_update_plugins'], ['auto_update' => 2, 'auto_update_plugins' => 1, 'auto_update_themes' => false, 'field' => 'auto_update_themes']] as $body) {
            $field = $body['field'];
            unset($body['field']);
            // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:40 (`{auto_update, auto_update_plugins, auto_update_themes}`)
            $this->actingAs($user)
                ->putJson("/api/projects/{$application->id}/wordpress/auto-update", $body)
                ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/AutoUpdatesView.vue:176
                ->assertJsonValidationErrors([$field]);
        }

        Http::assertNotSent(fn ($r) => $r->method() === 'PUT');
    }

    public function test_auto_update_show_maps_the_engine_settings_to_the_ca_values(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/routes/api.php:265-297 (wp/*), GET {data:{core,plugins,themes}}.
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/AutoUpdatesView.vue:32-45 reads
        // auto_update 0/1/2 and the two 0/1 flags.
        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:83
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => Http::response(['data' => [
                'core' => 'minor',
                'plugins' => 'off',
                'themes' => 'on',
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:34
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/AutoUpdatesView.vue:32 (`response.data.data`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/auto-update")
            ->assertOk()
            ->assertJsonPath('data.auto_update', 2)
            ->assertJsonPath('data.auto_update_plugins', 0)
            ->assertJsonPath('data.auto_update_themes', 1)
            ->assertJsonPath('data.updater_blocked_by', []);

        Http::assertSent(fn ($r) => $r->method() === 'GET'
            && str_contains($r->url(), '/wp/auto-update')
            && ($r['skip_plugins'] ?? null) == 1);
    }

    public function test_auto_update_show_passes_the_engine_blocked_by_through(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:83
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => Http::response(['data' => [
                'core' => 'off',
                'plugins' => 'on',
                'themes' => 'on',
                'blocked_by' => ['WP_AUTO_UPDATE_CORE', 'DISALLOW_FILE_MODS'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:34
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/AutoUpdatesView.vue:32 (`response.data.data`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/auto-update")
            ->assertOk()
            ->assertJsonPath('data.auto_update', 0)
            ->assertJsonPath('data.updater_blocked_by', ['WP_AUTO_UPDATE_CORE', 'DISALLOW_FILE_MODS']);
    }

    public function test_auto_update_show_drops_a_blocked_by_that_is_not_a_list(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Defensive (not an Engine shape): the Engine always sends a list; a string is not read as one.
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => Http::response(['data' => [
                'core' => 'on',
                'plugins' => 'on',
                'themes' => 'on',
                'blocked_by' => 'DISALLOW_FILE_MODS',
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:34
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates-settings.ts:46 (`response.data.data`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/auto-update")
            ->assertOk()
            ->assertJsonPath('data.updater_blocked_by', []);
    }

    public function test_auto_update_show_keeps_only_the_string_items_of_blocked_by(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Defensive (not an Engine shape): a list with non-string items; only the string is kept.
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => Http::response(['data' => [
                'core' => 'on',
                'plugins' => 'on',
                'themes' => 'on',
                'blocked_by' => ['DISALLOW_FILE_MODS', 5, null, ['x']],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:34
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates-settings.ts:46 (`response.data.data`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/auto-update")
            ->assertOk()
            ->assertJsonPath('data.updater_blocked_by', ['DISALLOW_FILE_MODS']);
    }

    public function test_auto_update_show_reports_plugins_and_themes_with_only_some_enabled(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/System/Project/PhpHosting/WordPress/AutoUpdate.php:44 (`plugins`/`themes` are `on` only when every item is enabled)
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => Http::response(['data' => [
                'core' => 'minor',
                'plugins' => 'off',
                'themes' => 'on',
                'plugin_items' => ['akismet' => 'enabled', 'hello' => 'disabled'],
                'theme_items' => ['twentytwentyfour' => 'enabled', 'twentytwentyfive' => 'enabled'],
                'blocked_by' => [],
            ]]),
        ]);

        // The switch reads off while only some plugins are enabled, and the CA shows the partial text next to it.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:34
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/AutoUpdatesView.vue:75 (`response.data.data`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/auto-update")
            ->assertOk()
            ->assertJsonPath('data.auto_update_plugins', 0)
            ->assertJsonPath('data.plugins', 'partial')
            ->assertJsonPath('data.auto_update_themes', 1)
            ->assertJsonPath('data.themes', 'all');
    }

    public function test_auto_update_show_reports_none_when_no_item_is_enabled(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/System/Project/PhpHosting/WordPress/AutoUpdate.php:44 (an empty item map aggregates to `on`)
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => Http::response(['data' => [
                'core' => 'off',
                'plugins' => 'off',
                'themes' => 'on',
                'plugin_items' => ['akismet' => 'disabled', 'hello' => 'disabled'],
                'theme_items' => [],
                'blocked_by' => [],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:34
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates-settings.ts:51 (`response.data.data`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/auto-update")
            ->assertOk()
            ->assertJsonPath('data.plugins', 'none')
            ->assertJsonPath('data.themes', 'all');
    }

    public function test_auto_update_show_reads_the_engine_switch_without_an_item_map(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Defensive (not an Engine shape): the Engine always sends `plugin_items`/`theme_items`; without them `on`/`off` decides.
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => Http::response(['data' => [
                'core' => 'on',
                'plugins' => 'on',
                'themes' => 'off',
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:34
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates-settings.ts:51 (`response.data.data`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/auto-update")
            ->assertOk()
            ->assertJsonPath('data.plugins', 'all')
            ->assertJsonPath('data.themes', 'none');
    }

    public function test_auto_update_switch_on_with_some_themes_enabled_enables_every_theme(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => function ($request) {
                if ($request->method() === 'GET') {
// Engine: core/app/System/Project/PhpHosting/WordPress/AutoUpdate.php:44
                    return Http::response(['data' => [
                        'core' => 'off',
                        'plugins' => 'on',
                        'themes' => 'off',
                        'plugin_items' => ['akismet' => 'enabled'],
                        'theme_items' => ['twentytwentyfour' => 'enabled', 'twentytwentyfive' => 'disabled'],
                        'blocked_by' => [],
                    ]]);
                }

// Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:134
                return Http::response(['data' => ['themes' => 'on']]);
            },
        ]);

        // The themes switch reads off (`auto_update_themes` 0) while some are enabled; turning it on sends 1.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:40 (`{auto_update, auto_update_plugins, auto_update_themes}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/auto-update", [
                'auto_update' => 0,
                'auto_update_plugins' => 1,
                'auto_update_themes' => 1,
            ])
            ->assertOk();

        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && ($r['themes'] ?? null) === 'on'
            && ! array_key_exists('plugins', $r->data())
            && ! array_key_exists('core', $r->data()));
    }

    public function test_sso_requires_an_integer_user(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:113 (`{user}`)
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingInstallationInProgressModal.vue:579 (field errors shown via `Api.getErrorMessage`)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/sso-url", ['user' => 'not-an-int'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user');
    }

    public function test_a_plugin_or_theme_list_that_answers_is_one_engine_call(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74 -> WpPluginController::index
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => [['name' => 'akismet', 'status' => 'active', 'version' => '5.3', 'update' => 'none']]]),
// Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> WpThemeController::index
            'engine.example.com/api/projects/wpsite/wp/themes*' => Http::response(['data' => [['name' => 'twentytwentyfour', 'status' => 'active', 'version' => '1.2', 'update' => 'none']]]),
        ]);

        foreach (['plugins' => 'akismet', 'themes' => 'twentytwentyfour'] as $list => $name) {
            // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:20 (plugins), :183 (themes)
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:245 (plugins `response.data.data`), :184 (themes)
            $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/{$list}")->assertOk()->assertJsonPath('data.0.name', $name);
        }

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/core'));
    }

    public function test_a_list_that_fails_on_an_installed_core_keeps_its_error(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74 (a wp-cli failure)
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['message' => 'Error: a plugin broke the list.'], 422),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
        // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugins-page.ts:104
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/plugins")->assertStatus(422);
    }

    public function test_themes_list_presents_the_keys_the_ca_reads(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The panel asks for `title` and `description` (`fields`), which WP-CLI then lists.
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 → Themes::list
        // (core/app/System/Project/PhpHosting/WordPress/Themes.php:24), WP-CLI `theme list --format=json`.
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes*' => Http::response(['data' => [
            ['name' => 'twentytwentyfour', 'title' => 'Twenty Twenty-Four', 'status' => 'active', 'update' => 'none', 'version' => '1.2',
                'update_version' => '', 'auto_update' => 'off', 'description' => 'A block theme.'],
        ]])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:43 (the CA maps `response.data.data`)
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/NewThemeCard.vue:62,88,104,108,115
        // (`title`/`name`, `description`, `update`, `version`, `status`),
        // packages/client-area/src/mixins/ThemesActionsMixin.js:172,197,205 (`update_version`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/themes")
            ->assertOk()
            ->assertJsonPath('data.0.type', 'marketplace')
            ->assertJsonPath('data.0.name', 'twentytwentyfour')
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.update', 'none')
            ->assertJsonPath('data.0.version', '1.2')
            ->assertJsonPath('data.0.title', 'Twenty Twenty-Four')
            ->assertJsonPath('data.0.description', 'A block theme.')
            ->assertJsonStructure(['data' => [[
                'type', 'name', 'status', 'update', 'version', 'title', 'description', 'update_version', 'application_id', 'async_status',
            ]]]);

        Http::assertSent(fn ($r) => $r->method() === 'GET'
            && str_contains($r->url(), '/wp/themes')
            && ($r['fields'] ?? null) === 'name,title,status,update,version,update_version,auto_update,description'
            && ($r['skip_plugins'] ?? null) == 1);
    }

    public function test_theme_search_returns_the_ca_shape(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // (core/app/System/Project/PhpHosting/WordPress/Themes.php:106), WP-CLI `theme search --format=json`
        // with the panel's `fields=` list (AbstractThemes::search:82).
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:136 → Themes::search
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes/search*' => Http::response(['data' => [
            ['name' => 'Astra', 'slug' => 'astra', 'rating' => 98, 'version' => '4.6', 'description' => 'A fast theme', 'screenshot_url' => '//ts.w.org/astra.png', 'preview_url' => 'https://wp-themes.com/astra'],
        ]])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:65
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/NewThemeCard.vue:55,75,79,94,109,126-128
        // (`slug`, `name`, `description`, `rating`, `preview_url`/`screenshot_url`; the install action uses `item.slug`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/themes/new/search/astra")
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Astra')
            ->assertJsonPath('data.0.slug', 'astra')
            ->assertJsonPath('data.0.rating', 98)
            ->assertJsonPath('data.0.version', '4.6')
            ->assertJsonPath('data.0.preview_url', 'https://wp-themes.com/astra')
            ->assertJsonPath('data.0.screenshot_url', '//ts.w.org/astra.png')
            ->assertJsonStructure(['data' => [[
                'type', 'name', 'slug', 'rating', 'description', 'version', 'preview_url', 'screenshot_url', 'featured',
            ]]]);

        Http::assertSent(fn ($r) => $r->method() === 'GET'
            && str_contains($r->url(), '/wp/themes/search')
            && ($r['term'] ?? null) === 'astra'
            && ($r['fields'] ?? null) === 'name,version,slug,rating,screenshot_url,preview_url,description'
            && ($r['skip_plugins'] ?? null) == 1);
    }

    public function test_plugin_search_returns_the_ca_shape(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // (core/app/System/Project/PhpHosting/WordPress/Plugins.php:114), WP-CLI `plugin search --format=json`
        // with the panel's `fields=` list (AbstractPlugins::search:216).
        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:136 → Plugins::search
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins/search*' => Http::response(['data' => [
            ['name' => 'Akismet', 'version' => '5.3', 'slug' => 'akismet', 'rating' => 96, 'last_updated' => '2024-01-01', 'requires' => '5.0', 'tested' => '6.6', 'active_installs' => 5000000, 'short_description' => 'Anti-spam', 'description' => 'Akismet blocks spam', 'icons' => ['1x' => 'https://ps.w.org/akismet/icon-128x128.png']],
        ]])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:65
        // CA reads: src/frontend/client-area/src/views/projects/project/plugins/NewPluginCard.vue:69,34,52,58,84
        // (`name`, `short_description`/`description`, `rating`, `active_installs`),
        // packages/client-area/src/mixins/PluginsActionsMixin.js:38 (`slug` for the install action)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/plugins/new/search/akismet")
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Akismet')
            ->assertJsonPath('data.0.slug', 'akismet')
            ->assertJsonPath('data.0.rating', 96)
            ->assertJsonPath('data.0.active_installs', 5000000)
            ->assertJsonPath('data.0.short_description', 'Anti-spam')
            // NewPluginTable.vue:172,176 reads the `tested` column.
            ->assertJsonPath('data.0.tested', '6.6')
            ->assertJsonStructure(['data' => [[
                'name', 'slug', 'rating', 'active_installs', 'short_description', 'description', 'tested', 'featured',
            ]]]);

        Http::assertSent(fn ($r) => $r->method() === 'GET'
            && str_contains($r->url(), '/wp/plugins/search')
            && ($r['term'] ?? null) === 'akismet'
            && ($r['fields'] ?? null) === 'name,version,slug,rating,last_updated,requires,tested,active_installs,short_description,description,icons'
            && ($r['skip_plugins'] ?? null) == 1);
    }

    public function test_plugin_list_uses_the_old_shape_and_async_status(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        \PanelAlpha\ClientArea\Models\WordPressAsyncStatus::query()->create([
            'application_id' => $application->id,
            'type' => 'plugin',
            'name' => 'akismet',
            'action' => 'install',
            'status' => 'pending',
        ]);

// Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74 → Plugins::list (core/app/System/Project/PhpHosting/WordPress/Plugins.php:24, `--fields`)
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => [
            ['name' => 'akismet', 'title' => 'Akismet Anti-spam', 'status' => 'inactive', 'update' => 'available', 'version' => '4.0', 'update_version' => '5.0',
                'auto_update' => 'off', 'description' => 'Used by millions.'],
        ]])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:18 (`async_status.install`),
        // packages/client-area/src/components/plugins/PluginTable.vue:60,101,104,132,138
        // (`status`, `version`, `update`, `activation_disabled`),
        // packages/client-area/src/mixins/PluginsActionsMixin.js:308,327,335 (`update_version`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/plugins")
            ->assertOk()
            ->assertJsonPath('data.0.name', 'akismet')
            ->assertJsonPath('data.0.application_id', $application->id)
            ->assertJsonPath('data.0.status', 'inactive')
            ->assertJsonPath('data.0.update', 'available')
            ->assertJsonPath('data.0.version', '4.0')
            ->assertJsonPath('data.0.update_version', '5.0')
            ->assertJsonPath('data.0.activation_disabled', false)
            ->assertJsonPath('data.0.title', 'Akismet Anti-spam')
            ->assertJsonPath('data.0.description', 'Used by millions.')
            ->assertJsonPath('data.0.async_status.install', 'pending');

        // The old panel's list carried title and description; the Engine's default fields do not.
        Http::assertSent(fn ($r) => str_contains($r->url(), '/wp/plugins')
            && ($r['fields'] ?? null) === 'name,title,status,update,version,update_version,auto_update,description');
    }

    /**
     * `wp plugin list` and `wp theme list` read the database, so a core that
     * cannot be queried lists nothing instead of answering the Engine's wp-cli
     * text as a 422, the rule the maintenance read follows. Both pages then
     * show their empty state. The list is asked first (one Engine call when it
     * answers); the core is read only after it failed. A site
     * whose database is down is not one of these: see the test after it.
     */
    #[DataProvider('unqueryableCores')]
    public function test_a_list_answers_nothing_when_the_core_cannot_be_queried(string $read, array $core): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74 (the wp-cli failure)
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['message' => 'Error: Error establishing a database connection.'], 422),
// Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 (the wp-cli failure)
            'engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['message' => 'Error: Error establishing a database connection.'], 422),
        ]);
        $this->fakeEngineWordPressCore('wpsite', $core);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:20,183 (the list `data.data`)
        // CA reads: src/frontend/client-area/src/entities/project/instance-actions.api.ts:20 (an empty list shows the empty state)
        // CA reads: src/frontend/client-area/src/entities/project/instance-actions.api.ts:20
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/{$read}")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Http::assertSent(fn ($r) => str_contains($r->url(), '/wp/core'));
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function unqueryableCores(): array
    {
        $cases = [];
        foreach (['plugins', 'themes'] as $read) {
            foreach (self::unqueryableCoreBodies() as $name => $core) {
                if (! str_contains($name, 'database down')) {
                    $cases["{$read} {$name}"] = [$read, $core];
                }
            }
        }

        return $cases;
    }

    /**
     * WordPress is there but its database is not (the site answers 500): an
     * empty list would say nothing is installed, so the lists answer why they
     * cannot be read.
     */
    #[DataProvider('databaseDownCores')]
    public function test_a_list_of_a_site_whose_database_is_down_says_so(string $read, array $core): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
// Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74 (the wp-cli failure)
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['message' => 'Error: Error establishing a database connection.'], 422),
// Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 (the wp-cli failure)
            'engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['message' => 'Error: Error establishing a database connection.'], 422),
        ]);
        $this->fakeEngineWordPressCore('wpsite', $core);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48 (the list `data.data`; themes: entities/project/instance-themes.api.ts:43)
        // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugins-page.ts:104 (the CA shows the refusal's `message`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/{$read}")
            ->assertStatus(422)
            ->assertJsonPath('message', \PanelAlpha\ClientArea\Support\EngineText::DATABASE_UNREACHABLE);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function databaseDownCores(): array
    {
        $cases = [];
        foreach (['plugins', 'themes'] as $read) {
            foreach (self::unqueryableCoreBodies() as $name => $core) {
                if (str_contains($name, 'database down')) {
                    $cases["{$read} {$name}"] = [$read, $core];
                }
            }
        }

        return $cases;
    }

    /** A catalogue search answers nothing for a core that cannot be queried. */
    #[DataProvider('unqueryableCatalogueCores')]
    public function test_a_catalogue_search_answers_nothing_when_the_core_cannot_be_queried(string $kind, array $core): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->fakeEngineWordPressCore('wpsite', $core);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:65 (plugins), :200 (themes)
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:65 (an empty list keeps the "Start Searching" card)
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:65
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/{$kind}/new/search/akismet")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Http::assertNotSent(fn ($r) => str_contains($r->url(), "/wp/{$kind}/search"));
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function unqueryableCatalogueCores(): array
    {
        $cases = [];
        foreach (['plugins', 'themes'] as $kind) {
            foreach (self::unqueryableCoreBodies() as $name => $core) {
                $cases["{$kind} {$name}"] = [$kind, $core];
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function unqueryableCoreBodies(): array
    {
        return [
            'without a wp-config.php' => ['installed' => false, 'version' => '7.1.4', 'state' => 'no_config'],
            'with the database down' => ['installed' => false, 'version' => '7.1.4', 'state' => 'db_unreachable'],
            'without a core' => ['installed' => false, 'version' => null, 'state' => 'no_core'],
            // An older Engine: `installed` false with a version is a database-down site.
            'with the database down on an Engine without a state' => ['installed' => false, 'version' => '7.1.4', 'state' => null],
        ];
    }

    public function test_wordpress_routes_require_authentication(): void
    {
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:20
        $this->getJson('/api/projects/1/wordpress/updates')->assertUnauthorized();
    }

    public function test_set_auto_update_requires_all_three_fields_like_the_old_request(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Old ToggleAutoUpdateRequest required each field; the CA sends all
        // three every time (AutoUpdates.vue:156-158, 177-179, 197-199).
        // CA: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/auto-updates.api.ts:40 (all three fields)
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/auto-updates/AutoUpdatesView.vue:176
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/auto-update", ['auto_update' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['auto_update_plugins', 'auto_update_themes']);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'wp/auto-update'));
    }

    public function test_core_update_accepts_an_untouched_backup_box(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // The dialog's "Create Backup" box starts unticked, which the CA sends as
        // `null`; the request reads that as `false` instead of refusing the update.
        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '6.6', 'create_backup' => null])
            ->assertStatus(202);

        $this->assertSame(WordPressAsyncStatus::PENDING, WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', WordPressAsyncStatus::CORE)
            ->value('status'));
    }

    public function test_core_update_sets_the_project_async_status_update(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '6.6'])
            ->assertStatus(202);

        // Old UpdateController::update set async_status.update = pending before
        // dispatching; the CA gates `hasUpdateInProgress()` on it
        // (Instances.js:246) and the Engine has no `update` key.
        $this->assertSame(WordPressAsyncStatus::PENDING, WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', WordPressAsyncStatus::CORE)
            ->value('status'));

        $presented = app(ProjectPresenter::class)->present($application->fresh(), $user);
        $this->assertSame('pending', $presented['async_status']['update']);
    }

    public function test_core_update_with_the_backup_box_starts_a_full_backup_before_queuing_the_update(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
        Http::fake([
            'engine.example.com/api/backup-containers' => Http::response(['data' => [['id' => 3, 'name' => 'local']]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
            'engine.example.com/api/projects/wpsite/backups' => Http::response(['data' => [
                'id' => 71,
                'kind' => 'manual',
                'contents' => ['files' => true, 'databases' => true],
                'items' => [],
                'async_status' => ['backup' => 'pending', 'source' => 'api', 'task_id' => 555],
            ]], 202),
        ]);

        // The update dialog's backup box: "tick the backup box if you want a backup first".
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version, create_backup}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '6.6', 'create_backup' => true])
            ->assertStatus(202);

        Http::assertSent(fn ($r) => $r->method() === 'POST'
            && str_ends_with($r->url(), '/api/projects/wpsite/backups')
            && $r['container'] === '3'
            && $r['files'] === true
            && $r['databases'] === true
            && $r['note'] === 'Before the WordPress update to 6.6');

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job): bool => $job->action === RunWordPressActionJob::CORE_UPDATE
            && $job->backupTaskId === 555
            && ($job->payload['version'] ?? null) === '6.6');
    }

    public function test_core_update_without_the_backup_box_makes_no_backup(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (an untouched box sends no `create_backup`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '6.6'])
            ->assertStatus(202);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/backups'));
        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job): bool => $job->backupTaskId === null);
    }

    public function test_core_update_with_the_backup_box_is_refused_when_no_backup_container_is_configured(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index, no container
        Http::fake(['engine.example.com/api/backup-containers' => Http::response(['data' => []])]);

        // The update is not queued without the backup it was asked to make; the CA gets the backups refusal.
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '6.6', 'create_backup' => true])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43 (the key-0 message on the dialog)
            ->assertJsonValidationErrors('0')
            ->assertJsonPath('errors.0.0', BackupService::NO_CONTAINER_REFUSAL);

        Queue::assertNothingPushed();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/wp/core/update'));
        $this->assertSame(0, WordPressAsyncStatus::query()->where('application_id', $application->id)->where('type', WordPressAsyncStatus::CORE)->count());
    }

    /**
     * The Engine refuses an older release (`Core::refuseOlderThanInstalled`) only inside the queued job, so the panel
     * refuses it before anything is queued or backed up.
     */
    public function test_core_update_to_an_older_release_is_refused_before_anything_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '7.2', 'state' => 'installed']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version, create_backup}`; the API takes any version)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '7.1.5', 'create_backup' => true])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43 (the refusal message on the dialog)
            ->assertJsonPath('errors.version.0', sprintf(WordPressService::CORE_DOWNGRADE_REFUSAL, '7.2', '7.1.5'));

        Queue::assertNothingPushed();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/backups') || str_contains($r->url(), '/wp/core/update'));
        $this->assertSame(0, WordPressAsyncStatus::query()->where('application_id', $application->id)->where('type', WordPressAsyncStatus::CORE)->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function coreUpdatesThatAreNotDowngrades(): array
    {
        return [
            'a newer release' => ['7.1.5', '7.2'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function coreUpdatesToTheInstalledRelease(): array
    {
        return [
            'the installed release' => ['7.2', '7.2'],
            'the installed release written x.y.0' => ['7.2', '7.2.0'],
            'an installed x.y.0 asked as x.y' => ['7.2.0', '7.2'],
        ];
    }

    /**
     * An "update" to the release already installed changes nothing (WP-CLI answers "up to date"), so it is refused
     * before anything is queued and no "Successfully Updated" e-mail goes out.
     */
    #[DataProvider('coreUpdatesToTheInstalledRelease')]
    public function test_core_update_to_the_installed_release_is_refused_before_anything_is_queued(string $installed, string $version): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => $installed, 'state' => 'installed']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => $version])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:203 (the refusal message in the dialog's alert)
            ->assertJsonPath('errors.version.0', sprintf(WordPressService::CORE_ALREADY_INSTALLED, $installed));

        Queue::assertNothingPushed();
        $this->assertSame(0, WordPressAsyncStatus::query()->where('application_id', $application->id)->where('type', WordPressAsyncStatus::CORE)->count());
    }

    #[DataProvider('coreUpdatesThatAreNotDowngrades')]
    public function test_core_update_that_is_not_a_downgrade_is_queued(string $installed, string $version): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => $installed, 'state' => 'installed']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => $version])
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job): bool => $job->action === RunWordPressActionJob::CORE_UPDATE
            && ($job->payload['version'] ?? null) === $version);
    }

    /**
     * `latest` on a site offered no newer release would run a bare `wp core update` that changes nothing, so it is
     * refused before anything is queued.
     */
    public function test_core_update_to_latest_on_an_up_to_date_site_is_refused_before_anything_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:134 -> WpCoreController::updates (no offers)
            'engine.example.com/api/projects/wpsite/wp/core/updates*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '7.2', 'state' => 'installed']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (the dialog values; the API takes `latest`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => 'latest'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:203 (the refusal message; the dialog stays open)
            ->assertJsonPath('errors.version.0', sprintf(WordPressService::CORE_UP_TO_DATE, '7.2'));

        Queue::assertNothingPushed();
        $this->assertSame(0, WordPressAsyncStatus::query()->where('application_id', $application->id)->where('type', WordPressAsyncStatus::CORE)->count());
    }

    /**
     * `latest` names the newest release the site is offered, so the queued update installs a known version and the
     * job's success means that version is installed.
     */
    public function test_core_update_to_latest_queues_the_newest_offered_release(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:134 -> WpCoreController::updates (`wp core check-update`)
            'engine.example.com/api/projects/wpsite/wp/core/updates*' => Http::response(['data' => [
                ['version' => '7.2', 'update_type' => 'major', 'package_url' => 'https://x'],
                ['version' => '7.1.10', 'update_type' => 'minor', 'package_url' => 'https://y'],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '7.1.5', 'state' => 'installed']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (the dialog values; the API takes `latest`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => 'latest'])
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job): bool => $job->action === RunWordPressActionJob::CORE_UPDATE
            && ($job->payload['version'] ?? null) === '7.2');
    }

    public function test_core_update_to_latest_is_queued_as_latest_when_the_offers_cannot_be_read(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63, a site that cannot load answers 422
        Http::fake(['engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['message' => 'Error establishing a database connection.'], 422)]);

        // The panel does not block an update it cannot judge; the Engine runs `latest` itself.
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (the dialog values; the API takes `latest`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => 'latest'])
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job): bool => ($job->payload['version'] ?? null) === 'latest');
    }

    public function test_core_update_is_queued_when_the_installed_version_cannot_be_read(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63, a site that cannot load answers 422
        Http::fake(['engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['message' => 'Error establishing a database connection.'], 422)]);

        // The Engine still refuses a downgrade itself; the panel does not block an update it cannot judge.
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '7.1.5'])
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class);
    }
}
