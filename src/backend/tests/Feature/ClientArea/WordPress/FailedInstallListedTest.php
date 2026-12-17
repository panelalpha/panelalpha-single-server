<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\PluginPresenter;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\ThemePresenter;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * An install of a slug WordPress.org does not have answers 202 and fails in the queue. The list a caller polls must
 * then say `install: failed` for a while instead of dropping the row as if nothing had been asked.
 */
class FailedInstallListedTest extends TestCase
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

    private function runFailedInstall(Application $application, string $type, string $slug): void
    {
        $theme = $type === WordPressAsyncStatus::THEME;
        WordPressAsyncStatus::query()->create([
            'application_id' => $application->id, 'type' => $type, 'name' => $slug, 'action' => 'install', 'status' => WordPressAsyncStatus::PENDING,
        ]);

        (new RunWordPressActionJob(
            $application->id,
            $theme ? RunWordPressActionJob::THEME_INSTALL : RunWordPressActionJob::PLUGIN_INSTALL,
            $theme ? 'user.instance.theme.install_finished' : 'user.instance.plugin.install_finished',
            $theme ? 'user.instance.theme.install_failed' : 'user.instance.plugin.install_failed',
            ['slug' => $slug],
            $type,
            $slug,
            'install',
        ))->handle(app(PluginPresenter::class), app(ThemePresenter::class));
    }

    public function test_a_failed_plugin_install_stays_listed_as_failed(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:292 -> install; WP-CLI ends "No plugins installed."
            'engine.example.com/api/projects/wpsite/wp/plugins/install*' => Http::response(['message' => "Warning: Couldn't find 'no-such-plugin' in the WordPress.org plugin directory.\nError: No plugins installed."], 500),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => [
                ['name' => 'akismet', 'status' => 'active', 'update' => 'none', 'version' => '5.3'],
            ]]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        $this->runFailedInstall($application, WordPressAsyncStatus::PLUGIN, 'no-such-plugin');

        // Read twice: the first read must not delete what the second one shows.
        foreach ([1, 2] as $read) {
            $this->actingAs($user)
                // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
                ->getJson("/api/projects/{$application->id}/wordpress/plugins")
                ->assertOk()
                // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
                ->assertJsonCount(2, 'data')
                // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
                ->assertJsonPath('data.1.name', 'no-such-plugin')
                // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
                ->assertJsonPath('data.1.status', null)
                // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
                ->assertJsonPath('data.1.async_status', ['install' => WordPressAsyncStatus::FAILED])
                // The reason the notification gave, for a caller that polls the list.
                ->assertJsonPath('data.1.async_message', "Warning: Couldn't find 'no-such-plugin' in the WordPress.org plugin directory.\nError: No plugins installed.")
                // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
                ->assertJsonPath('data.0.async_message', null);
        }
    }

    /**
     * WordPress bundles Hello Dolly as `hello`, so the catalogue's `hello-dolly` is refused before WP-CLI runs; the
     * failed row says why.
     */
    public function test_a_refused_install_is_listed_with_its_reason(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74 (fields incl. title)
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => [
                ['name' => 'hello', 'title' => 'Hello Dolly', 'status' => 'inactive', 'update' => 'none', 'version' => '1.7.2'],
            ]]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        $this->runFailedInstall($application, WordPressAsyncStatus::PLUGIN, 'hello-dolly');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
            ->getJson("/api/projects/{$application->id}/wordpress/plugins")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
            ->assertJsonPath('data.1.name', 'hello-dolly')
            // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
            ->assertJsonPath('data.1.async_status', ['install' => WordPressAsyncStatus::FAILED])
            // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
            ->assertJsonPath('data.1.async_message', sprintf(RunWordPressActionJob::ALREADY_INSTALLED, 'Hello Dolly', 'hello'));

        // A new try starts without the old reason.
        Queue::fake();
        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/hello-dolly/install")
            ->assertStatus(202);
        $row = WordPressAsyncStatus::query()->where('application_id', $application->id)->where('name', 'hello-dolly')->firstOrFail();
        $this->assertSame(WordPressAsyncStatus::PENDING, $row->status);
        $this->assertNull($row->message);
    }

    public function test_a_failed_theme_install_stays_listed_as_failed(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:292 -> Themes::install; WP-CLI ends "No themes installed."
            'engine.example.com/api/projects/wpsite/wp/themes/install*' => Http::response(['message' => "Warning: Couldn't find 'no-such-theme' in the WordPress.org theme directory.\nError: No themes installed."], 500),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> Themes::list
            'engine.example.com/api/projects/wpsite/wp/themes*' => Http::response(['data' => [
                ['name' => 'twentytwentyfive', 'status' => 'active', 'version' => '1.2', 'update' => 'none'],
            ]]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        $this->runFailedInstall($application, WordPressAsyncStatus::THEME, 'no-such-theme');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:43
            ->getJson("/api/projects/{$application->id}/wordpress/themes")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-themes.api.ts:43
            ->assertJsonCount(2, 'data')
            // CA reads: src/frontend/client-area/src/entities/project/instance-themes.api.ts:43
            ->assertJsonPath('data.1.name', 'no-such-theme')
            // CA reads: src/frontend/client-area/src/entities/project/instance-themes.api.ts:43
            ->assertJsonPath('data.1.async_status', ['install' => WordPressAsyncStatus::FAILED])
            // CA reads: src/frontend/client-area/src/entities/project/instance-themes.api.ts:43
            ->assertJsonPath('data.1.async_message', "Warning: Couldn't find 'no-such-theme' in the WordPress.org theme directory.\nError: No themes installed.");
    }

    public function test_a_failed_install_leaves_the_list_once_it_is_old(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Notification::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:292 -> install; WP-CLI ends "No plugins installed."
            'engine.example.com/api/projects/wpsite/wp/plugins/install*' => Http::response(['message' => 'Error: No plugins installed.'], 500),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => []]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        $this->runFailedInstall($application, WordPressAsyncStatus::PLUGIN, 'no-such-plugin');
        $this->travel(WordPressAsyncStatus::FAILED_INSTALL_SHOWN_SECONDS + 60)->seconds();

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
            ->getJson("/api/projects/{$application->id}/wordpress/plugins")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
            ->assertJsonCount(0, 'data');

        $this->assertFalse(WordPressAsyncStatus::query()->where('application_id', $application->id)->where('name', 'no-such-plugin')->exists());
    }
}
