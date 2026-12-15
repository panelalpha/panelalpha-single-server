<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\PluginPresenter;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\ThemePresenter;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A plugin or theme installed through the panel gets auto-updates when the
 * project's plugins (or themes) have them on for all or some of them, as the
 * old panel did: the setting is read before the install, an item that was
 * already installed keeps its own, and neither the read nor the enabling
 * fails the install.
 *
 * An Engine that lists `wp_auto_update_items` gets the new item in `PUT
 * wp/auto-update {plugin_items|theme_items: {<slug>: on}}`; an older one gets
 * `wp plugin|theme auto-updates enable <slug>` on `POST wp/command`.
 *
 * Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:83 (the read),
 * core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:154 (the item write),
 * core/app/Lib/Host/ApiFeatures.php:21 (`wp_auto_update_items`),
 * core/app/Http/Controllers/User/Wp/WpCliController.php:61 (`wp plugin|theme auto-updates enable <slug>`).
 */
class NewItemAutoUpdatesTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function application(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite', ['details' => ['template' => 'dind']]),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    /**
     * An Engine that takes single items in `PUT wp/auto-update`.
     */
    private function engineWithItemAutoUpdates(): void
    {
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), [
            'features' => [EngineFeatures::PROJECT_SOURCE, EngineFeatures::WP_AUTO_UPDATE_ITEMS],
        ]);
    }

    /**
     * @param  array<string, mixed>  $autoUpdate  the `data` of `GET wp/auto-update`
     * @param  array<string, mixed>  $command  the answer of `POST wp/command`
     * @param  PromiseInterface|null  $put  the answer of `PUT wp/auto-update`; null echoes the fields sent
     */
    private function fakeEngine(array $autoUpdate, array $command = ['exit_code' => 0, 'stdout' => 'Success: Enabled 1 of 1 auto-updates.', 'stderr' => ''], ?PromiseInterface $put = null): void
    {
        Http::fake([
            // Engine: core/app/System/Project/PhpHosting/WordPress/AutoUpdate.php:52-59 (GET: `plugin_items`/`theme_items`, name => enabled|disabled), :96 (PUT: the fields written)
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => static fn (Request $r): PromiseInterface => $r->method() === 'PUT' ? ($put ?? Http::response(['data' => $r->data()])) : Http::response(['data' => $autoUpdate]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(), the bare {exit_code, stdout, stderr}
            'engine.example.com/api/projects/wpsite/wp/command*' => Http::response($command),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:292 → Plugins::install, `{data:{plugin,message}}`
            'engine.example.com/api/projects/wpsite/wp/plugins/install*' => Http::response(['data' => ['plugin' => 'akismet']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:292 → Themes::install, `{data:{theme,message}}`
            'engine.example.com/api/projects/wpsite/wp/themes/install*' => Http::response(['data' => ['theme' => 'astra']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:192 → `{data:{name,…}}`
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet*' => Http::response(['data' => [
                'name' => 'akismet', 'status' => 'inactive', 'version' => '5.3', 'update' => 'none',
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 → Themes::list
            'engine.example.com/api/projects/wpsite/wp/themes*' => Http::response(['data' => [
                ['name' => 'astra', 'status' => 'inactive', 'version' => '4.0'],
            ]]),
        ]);
    }

    private function install(Application $application, string $type, string $slug, bool $force = false): void
    {
        $job = new RunWordPressActionJob(
            $application->id,
            $type === WordPressAsyncStatus::THEME ? RunWordPressActionJob::THEME_INSTALL : RunWordPressActionJob::PLUGIN_INSTALL,
            "user.instance.{$type}.install_finished",
            "user.instance.{$type}.install_failed",
            $force ? ['slug' => $slug, 'force' => true] : ['slug' => $slug],
            $type,
            $slug,
            'install',
        );

        $job->handle(app(PluginPresenter::class), app(ThemePresenter::class));
    }

    /**
     * @return list<string> `METHOD path` of the Engine calls on the project, in order
     */
    private function projectCalls(): array
    {
        $calls = [];
        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (str_contains($path, '/projects/wpsite/')) {
                $calls[] = $request->method().' '.substr($path, strlen('/api/projects/wpsite/'));
            }
        }

        return $calls;
    }

    private function assertEnabled(string $type, string $slug): void
    {
        Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST'
            && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/projects/wpsite/wp/command')
            && $r->data() === ['args' => [$type, 'auto-updates', 'enable', $slug]]);
    }

    private function assertNotEnabled(): void
    {
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/wp/command')
            || ($r->method() === 'PUT' && str_contains($r->url(), '/wp/auto-update')));
    }

    /**
     * @return list<array<string, mixed>> the bodies of `PUT wp/auto-update`
     */
    private function itemWrites(): array
    {
        $bodies = [];
        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            if ($request->method() === 'PUT' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/projects/wpsite/wp/auto-update')) {
                $bodies[] = $request->data();
            }
        }

        return $bodies;
    }

    public function test_a_plugin_installed_while_only_some_plugins_have_auto_updates_gets_them(): void
    {
        $application = $this->application(User::factory()->create());
        Notification::fake();
        $this->fakeEngine([
            'core' => 'minor', 'plugins' => 'off', 'themes' => 'off',
            'plugin_items' => ['hello' => 'enabled', 'classic-editor' => 'disabled'],
            'theme_items' => ['twentytwentyfive' => 'disabled'],
        ]);

        $this->install($application, WordPressAsyncStatus::PLUGIN, 'akismet');

        $this->assertEnabled('plugin', 'akismet');
        // Read before the install, enabled after it.
        $calls = $this->projectCalls();
        $this->assertLessThan(array_search('POST wp/plugins/install', $calls, true), array_search('GET wp/auto-update', $calls, true));
        $this->assertGreaterThan(array_search('POST wp/plugins/install', $calls, true), array_search('POST wp/command', $calls, true));
    }

    public function test_a_plugin_installed_while_every_plugin_has_auto_updates_gets_them(): void
    {
        $application = $this->application(User::factory()->create());
        Notification::fake();
        $this->fakeEngine([
            'core' => 'minor', 'plugins' => 'on', 'themes' => 'off',
            'plugin_items' => ['hello' => 'enabled'],
            'theme_items' => ['twentytwentyfive' => 'disabled'],
        ]);

        $this->install($application, WordPressAsyncStatus::PLUGIN, 'akismet');

        $this->assertEnabled('plugin', 'akismet');
    }

    public function test_a_plugin_installed_while_no_plugin_has_auto_updates_gets_none(): void
    {
        $application = $this->application(User::factory()->create());
        Notification::fake();
        $this->fakeEngine([
            'core' => 'minor', 'plugins' => 'off', 'themes' => 'on',
            'plugin_items' => ['hello' => 'disabled'],
            'theme_items' => ['twentytwentyfive' => 'enabled'],
        ]);

        $this->install($application, WordPressAsyncStatus::PLUGIN, 'akismet');

        Http::assertSent(static fn (Request $r): bool => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/wp/plugins/install'));
        $this->assertNotEnabled();
    }

    public function test_a_plugin_that_was_already_installed_keeps_its_own_setting(): void
    {
        $application = $this->application(User::factory()->create());
        Notification::fake();
        $this->fakeEngine([
            'core' => 'minor', 'plugins' => 'off', 'themes' => 'off',
            'plugin_items' => ['hello' => 'enabled', 'akismet' => 'disabled'],
            'theme_items' => [],
        ]);

        $this->install($application, WordPressAsyncStatus::PLUGIN, 'akismet', force: true);

        Http::assertSent(static fn (Request $r): bool => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/wp/plugins/install'));
        $this->assertNotEnabled();
    }

    public function test_a_theme_installed_while_some_themes_have_auto_updates_gets_them(): void
    {
        $application = $this->application(User::factory()->create());
        Notification::fake();
        $this->fakeEngine([
            'core' => 'minor', 'plugins' => 'off', 'themes' => 'off',
            'plugin_items' => ['hello' => 'disabled'],
            'theme_items' => ['twentytwentyfour' => 'enabled', 'twentytwentyfive' => 'disabled'],
        ]);

        $this->install($application, WordPressAsyncStatus::THEME, 'astra');

        $this->assertEnabled('theme', 'astra');
    }

    public function test_a_failed_enabling_does_not_fail_the_install(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        $this->fakeEngine(
            [
                'core' => 'minor', 'plugins' => 'on', 'themes' => 'on',
                'plugin_items' => ['hello' => 'enabled'],
                'theme_items' => ['twentytwentyfive' => 'enabled'],
            ],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: Could not enable auto-updates.'],
        );

        $this->install($application, WordPressAsyncStatus::PLUGIN, 'akismet');

        $this->assertEnabled('plugin', 'akismet');
        $this->assertSame(
            WordPressAsyncStatus::FINISHED,
            WordPressAsyncStatus::query()->where('application_id', $application->id)->where('name', 'akismet')->value('status'),
        );
        Notification::assertSentTo($user, ApplicationNotification::class, fn (ApplicationNotification $n) => $n->broadcastType() === 'user.instance.plugin.install_finished');
    }

    public function test_an_unreadable_setting_installs_without_auto_updates(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:83 (a WP-CLI failure is a 422)
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => Http::response(['message' => 'WP-CLI failed.'], 422),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:292 → Plugins::install, `{data:{plugin,message}}`
            'engine.example.com/api/projects/wpsite/wp/plugins/install*' => Http::response(['data' => ['plugin' => 'akismet']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:192 → `{data:{name,…}}`
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet*' => Http::response(['data' => ['name' => 'akismet', 'status' => 'inactive']]),
        ]);

        $this->install($application, WordPressAsyncStatus::PLUGIN, 'akismet');

        Http::assertSent(static fn (Request $r): bool => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/wp/plugins/install'));
        $this->assertNotEnabled();
        Notification::assertSentTo($user, ApplicationNotification::class, fn (ApplicationNotification $n) => $n->broadcastType() === 'user.instance.plugin.install_finished');
    }

    public function test_an_engine_with_item_auto_updates_gets_the_new_plugin_in_its_put(): void
    {
        $application = $this->application(User::factory()->create());
        $this->engineWithItemAutoUpdates();
        Notification::fake();
        $this->fakeEngine([
            'core' => 'minor', 'plugins' => 'off', 'themes' => 'off',
            'plugin_items' => ['hello' => 'enabled', 'classic-editor' => 'disabled'],
            'theme_items' => ['twentytwentyfive' => 'disabled'],
        ]);

        $this->install($application, WordPressAsyncStatus::PLUGIN, 'akismet');

        $this->assertSame([['plugin_items' => ['akismet' => 'on']]], $this->itemWrites());
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/wp/command'));
        // Read before the install, written after it.
        $calls = $this->projectCalls();
        $this->assertLessThan(array_search('POST wp/plugins/install', $calls, true), array_search('GET wp/auto-update', $calls, true));
        $this->assertGreaterThan(array_search('POST wp/plugins/install', $calls, true), array_search('PUT wp/auto-update', $calls, true));
    }

    public function test_an_engine_with_item_auto_updates_gets_the_new_theme_in_its_put(): void
    {
        $application = $this->application(User::factory()->create());
        $this->engineWithItemAutoUpdates();
        Notification::fake();
        $this->fakeEngine([
            'core' => 'minor', 'plugins' => 'off', 'themes' => 'on',
            'plugin_items' => ['hello' => 'disabled'],
            'theme_items' => ['twentytwentyfive' => 'enabled'],
        ]);

        $this->install($application, WordPressAsyncStatus::THEME, 'astra');

        $this->assertSame([['theme_items' => ['astra' => 'on']]], $this->itemWrites());
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/wp/command'));
    }

    public function test_an_engine_with_item_auto_updates_gets_no_put_while_no_plugin_has_them(): void
    {
        $application = $this->application(User::factory()->create());
        $this->engineWithItemAutoUpdates();
        Notification::fake();
        $this->fakeEngine([
            'core' => 'minor', 'plugins' => 'off', 'themes' => 'on',
            'plugin_items' => ['hello' => 'disabled'],
            'theme_items' => ['twentytwentyfive' => 'enabled'],
        ]);

        $this->install($application, WordPressAsyncStatus::PLUGIN, 'akismet');

        Http::assertSent(static fn (Request $r): bool => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/wp/plugins/install'));
        $this->assertNotEnabled();
    }

    public function test_an_item_the_engine_does_not_find_installed_is_logged_and_the_install_finishes(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->engineWithItemAutoUpdates();
        Notification::fake();
        Log::spy();
        $this->fakeEngine(
            [
                'core' => 'minor', 'plugins' => 'on', 'themes' => 'on',
                'plugin_items' => ['hello' => 'enabled'],
                'theme_items' => ['twentytwentyfive' => 'enabled'],
            ],
            // Engine: core/app/System/Project/PhpHosting/WordPress/AutoUpdate.php:229 refuseMissingItems -> ProblemException::of (core/app/Exceptions/ProblemException.php:42)
            put: Http::response([
                'message' => "No plugin 'akismet' is installed.",
                'errors' => ['plugin_items.akismet' => ["No plugin 'akismet' is installed."]],
                'problems' => [['field' => 'plugin_items.akismet', 'code' => 'plugin_not_installed', 'message' => "No plugin 'akismet' is installed."]],
            ], 422),
        );

        $this->install($application, WordPressAsyncStatus::PLUGIN, 'akismet');

        $this->assertSame([['plugin_items' => ['akismet' => 'on']]], $this->itemWrites());
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/wp/command'));
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => str_starts_with($message, 'Could not enable WordPress auto-updates')
            && $context['slug'] === 'akismet')->once();
        $this->assertSame(
            WordPressAsyncStatus::FINISHED,
            WordPressAsyncStatus::query()->where('application_id', $application->id)->where('name', 'akismet')->value('status'),
        );
        Notification::assertSentTo($user, ApplicationNotification::class, fn (ApplicationNotification $n) => $n->broadcastType() === 'user.instance.plugin.install_finished');
    }

    public function test_the_engine_call_takes_one_slug_and_an_item_already_enabled_is_no_error(): void
    {
        $application = $this->application(User::factory()->create());
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(); WP-CLI exits 1 for an item already enabled
            'engine.example.com/api/projects/wpsite/wp/command*' => Http::response(['exit_code' => 1, 'stdout' => '', 'stderr' => 'Warning: Auto-updates already enabled for plugin akismet.']),
        ]);
        $api = new WordPressApi($application->engine(), $application->wordpressInstallPath());

        $api->enableItemAutoUpdate($application->engineProject(), 'plugin', 'akismet');

        foreach (['--all', '--exec=phpinfo();', 'a b', '../x'] as $name) {
            try {
                $api->enableItemAutoUpdate($application->engineProject(), 'plugin', $name);
                $this->fail("{$name} was sent to WP-CLI.");
            } catch (\InvalidArgumentException) {
                // refused before any call
            }
        }
        Http::assertSentCount(1); // the one valid call: the refused names reach no Engine
    }
}
