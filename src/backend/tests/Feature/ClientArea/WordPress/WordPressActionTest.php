<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\InstallAssetRequest;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Projects\DeployState;
use PanelAlpha\ClientArea\Projects\WordPressService;
use PanelAlpha\ClientArea\Support\EngineText;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * WordPress plugin/theme/core write operations – sync
 * activate/delete and queued install/update.
 * @see packages/client-area/src/mixins/{PluginsActionsMixin,UsersActionsMixin}.js
 * @see Engine core/routes/api.php:265-297 (wp/*)
 */
class WordPressActionTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * @param  list<array<string, mixed>>  $tasks  the Engine's active tasks
     */
    private function application(User $user, array $tasks = []): Application
    {
        $this->configureEngine();
        $this->activeEngineTasks = $tasks;
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        // WordPress endpoints require a detected WordPress project.
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    public function test_activate_and_deactivate_plugin_hit_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Deactivate asks first whether WordPress has the plugin.
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244 -> WpPluginController::installed
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/installed*' => Http::response(['data' => ['plugin' => 'akismet', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:339 -> WpPluginController::activate
            'engine.example.com/api/projects/wpsite/wp/plugins/*' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/akismet/activate")
            ->assertOk();

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/akismet/deactivate")
            ->assertOk();

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/wp/plugins/akismet/activate'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/wp/plugins/akismet/deactivate'));
    }

    public function test_update_plugin_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins/akismet/installed*' => Http::response(['data' => ['plugin' => 'akismet', 'installed' => true]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:86
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/akismet/update")
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->action === RunWordPressActionJob::PLUGIN_UPDATE
            && $job->finishedType === 'user.instance.plugin.update_finished');
    }

    public function test_install_plugin_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins/woocommerce/installed*' => Http::response(['data' => ['plugin' => 'woocommerce', 'installed' => false]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-woocommerce.api.ts:19 (`{slug}`)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/woocommerce/install")
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->action === RunWordPressActionJob::PLUGIN_INSTALL
            && $job->payload['slug'] === 'woocommerce');
    }

    /**
     * The route's `{name}` is any string; one that is no wordpress.org slug
     * is refused before it is queued.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notSlugs')]
    public function test_an_install_whose_name_is_no_slug_is_refused_and_leaves_no_row(string $name): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71 (`{slug}`)
        // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79 (the failed install's message)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/".rawurlencode($name).'/install')
            ->assertStatus(422)
            ->assertJsonPath('errors.slug.0', \PanelAlpha\ClientArea\Http\Requests\Project\WordPress\InstallAssetRequest::SLUG_REFUSAL);

        Queue::assertNothingPushed();
        $this->assertSame(0, \PanelAlpha\ClientArea\Models\WordPressAsyncStatus::query()->where('application_id', $application->id)->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notSlugs(): array
    {
        return [
            'SQL-looking' => ["' OR 1=1 --"],
            'too long' => [str_repeat('a', 5000)],
            'spaces' => ['my plugin'],
        ];
    }

    /**
     * The General screen's one-click WooCommerce install sends `activate`, so the
     * queued install also turns the plugin on.
     */
    public function test_the_one_click_woocommerce_install_queues_the_activation(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-woocommerce.api.ts:19 (new: instance-woocommerce.api.ts sends `{activate: true}`)
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/woocommerce/install", ['activate' => true])
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->action === RunWordPressActionJob::PLUGIN_INSTALL
            && $job->payload['slug'] === 'woocommerce' && $job->payload['activate'] === true);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-woocommerce.api.ts:19
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/woocommerce/install", ['activate' => 'yes'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/InstanceView.vue:623
            ->assertJsonValidationErrors('activate');
    }

    /**
     * The Engine installs by slug only and drops unknown fields, so a `url`
     * would install the latest release of the slug instead of the archive.
     * The old route read no body.
     */
    public function test_an_install_from_a_url_is_refused_and_force_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        foreach (['plugins/new/hello-dolly', 'themes/new/astra'] as $path) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148 (the CA sends no body; an API client's `url`)
                ->postJson("/api/projects/{$application->id}/wordpress/{$path}/install", ['url' => 'https://downloads.wordpress.org/plugin/hello-dolly.1.6.zip'])
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:101
                ->assertJsonPath('errors.url.0', InstallAssetRequest::URL_REFUSAL);
            // A `file` is refused too, not dropped.
            $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:148 (the CA sends no body; an API client's `file`)
                ->postJson("/api/projects/{$application->id}/wordpress/{$path}/install", ['file' => 'hello-dolly.1.6.zip'])
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/entities/project/ui/backups/AutomaticBackupsConfirmation.vue:101
                ->assertJsonPath('errors.file.0', InstallAssetRequest::FILE_REFUSAL);
        }
        Queue::assertNothingPushed();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/hello-dolly/install", ['force' => true])
            ->assertStatus(202);
        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->action === RunWordPressActionJob::PLUGIN_INSTALL
            && $job->payload['slug'] === 'hello-dolly' && $job->payload['force'] === true);
    }

    public function test_activate_theme_hits_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:339 → WpThemeController::activate,
        // 200 `{data:{theme,message}}`.
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes/*' => Http::response(['data' => ['theme' => 'astra', 'message' => 'Success: Switched to \'astra\'.']])]);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:78
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/themes/astra/activate")
            ->assertOk();

        Http::assertSent(fn ($r) => $r->method() === 'POST'
            && str_ends_with($r->url(), '/wp/themes/astra/activate'));
    }

    /**
     * WP-CLI flags a bundled theme newer than wordpress.org's with
     * `update: "version higher than expected"`; only `available` is an update.
     */
    public function test_a_theme_wp_cli_cannot_update_is_listed_without_an_update(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
        $this->fakeEngineWordPressCore('wpsite');
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> WpThemeController::index (`wp theme list`)
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['data' => [
            ['name' => 'twentytwentyfive', 'status' => 'active', 'version' => '1.6', 'update' => 'version higher than expected'],
            ['name' => 'astra', 'status' => 'inactive', 'version' => '4.0', 'update' => 'available', 'update_version' => '4.1'],
            ['name' => 'sydney', 'status' => 'inactive', 'version' => '2.0', 'update' => 'none'],
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:43 (new: ThemeCard.vue:263, ThemeReadMoreModal.vue:139 read `update`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/themes")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/ThemeCard.vue:263 (only `available` offers the update)
            ->assertJsonPath('data.0.update', 'none')
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/ThemeCard.vue:263
            ->assertJsonPath('data.1.update', 'available')
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/ThemeCard.vue:263
            ->assertJsonPath('data.2.update', 'none');
    }

    public function test_delete_theme_hits_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
        $this->fakeEngineWordPressCore('wpsite');
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> WpThemeController::index
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['data' => [
            ['name' => 'twentytwentyfour', 'status' => 'active'],
            ['name' => 'astra', 'status' => 'inactive'],
        ]])]);
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:427 → WpThemeController::destroy,
        // 200 `{data:{theme,message}}`.
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes/astra' => Http::response(['data' => ['theme' => 'astra', 'message' => "Success: Deleted theme 'astra'."]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:88
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/themes/astra")
            ->assertOk();

        Http::assertSent(fn ($r) => $r->method() === 'DELETE'
            && str_ends_with($r->url(), '/wp/themes/astra'));
    }

    public function test_the_active_theme_is_refused_in_the_panels_words(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
        $this->fakeEngineWordPressCore('wpsite');
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> WpThemeController::index
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['data' => [
            ['name' => 'astra', 'status' => 'active'],
            ['name' => 'twentytwentyfour', 'status' => 'inactive'],
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:88
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/themes/astra")
            ->assertStatus(422)
            ->assertJsonPath('message', WordPressService::ACTIVE_THEME_REFUSAL)
            ->assertJsonPath('errors.theme.0', WordPressService::ACTIVE_THEME_REFUSAL);

        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE');
    }

    /**
     * WP-CLI answers success for a theme it does not have, so a theme WordPress does not list (or a queued install
     * has not put in place yet) is not reported as deleted.
     */
    public function test_a_theme_wordpress_does_not_list_is_not_reported_as_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
        $this->fakeEngineWordPressCore('wpsite');
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> WpThemeController::index
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['data' => [
            ['name' => 'twentytwentyfour', 'status' => 'active'],
        ]])]);

        foreach ([WordPressAsyncStatus::PENDING, WordPressAsyncStatus::IN_PROGRESS] as $status) {
            WordPressAsyncStatus::query()->updateOrCreate(
                ['application_id' => $application->id, 'type' => WordPressAsyncStatus::THEME, 'name' => 'sydney'],
                ['action' => 'install', 'status' => $status],
            );

            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:88
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
            $this->actingAs($user)
                ->deleteJson("/api/projects/{$application->id}/wordpress/themes/sydney")
                ->assertStatus(409)
                ->assertJsonPath('message', "The theme 'sydney' is still being installed. Delete it when the install has finished.");
        }

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:88
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/themes/nosuchtheme")
            ->assertStatus(404)
            ->assertJsonPath('message', "The theme 'nosuchtheme' is not installed.");

        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE');
    }

    /**
     * A failed install, or one a dead worker left pending, stays listed; its
     * delete clears the row as a plugin's does, without asking WP-CLI to
     * delete a theme it does not have.
     */
    public function test_a_missing_theme_whose_install_failed_or_went_stale_is_cleaned_up(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
        $this->fakeEngineWordPressCore('wpsite');
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> WpThemeController::index
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['data' => [
            ['name' => 'twentytwentyfour', 'status' => 'active'],
        ]])]);
        foreach (['failed-one' => WordPressAsyncStatus::FAILED, 'stale-one' => WordPressAsyncStatus::PENDING] as $theme => $status) {
            WordPressAsyncStatus::query()->create([
                'application_id' => $application->id, 'type' => WordPressAsyncStatus::THEME, 'name' => $theme, 'action' => 'install', 'status' => $status,
            ]);
        }
        WordPressAsyncStatus::query()->where('name', 'stale-one')->toBase()
            ->update(['updated_at' => now()->subSeconds(RunWordPressActionJob::TIMEOUT_SECONDS + 60)]);

        foreach (['failed-one', 'stale-one'] as $theme) {
            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:88
            $this->actingAs($user)
                ->deleteJson("/api/projects/{$application->id}/wordpress/themes/{$theme}")
                ->assertOk();
        }

        $this->assertFalse(WordPressAsyncStatus::query()->where('application_id', $application->id)->where('type', WordPressAsyncStatus::THEME)->exists());
        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE');
    }

    public function test_the_engine_answer_is_kept_when_the_theme_list_cannot_be_read(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status (database down)
        $this->fakeEngineWordPressCore('wpsite', ['state' => 'db_unreachable']);
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:427 -> WpThemeController::destroy
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes/astra' => Http::response(['message' => "Error: The 'astra' theme is not installed."], 422)]);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:88
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/themes/astra")
            ->assertStatus(422)
            ->assertJsonPath('message', "Error: The 'astra' theme is not installed.");

        Http::assertSent(fn ($r) => $r->method() === 'DELETE'
            && str_ends_with($r->url(), '/wp/themes/astra'));
        Http::assertNotSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/wp/themes'));
    }

    public function test_an_unreadable_theme_list_lets_the_engine_answer_the_delete(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
        $this->fakeEngineWordPressCore('wpsite');
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> WpThemeController::index (WP-CLI cannot run)
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['message' => 'Error: Error establishing a database connection.'], 422)]);
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:427 -> WpThemeController::destroy
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes/astra' => Http::response(['message' => 'Error: Error establishing a database connection.'], 422)]);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:88
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/themes/astra")
            ->assertStatus(422)
            // WP-CLI's own line named no cause the customer could act on.
            ->assertJsonPath('message', \PanelAlpha\ClientArea\Support\EngineText::DATABASE_UNREACHABLE);

        Http::assertSent(fn ($r) => $r->method() === 'DELETE'
            && str_ends_with($r->url(), '/wp/themes/astra'));
    }

    /** As in the old panel, an update of a plugin or theme WordPress does not have fails at once. */
    public function test_an_update_of_a_plugin_or_theme_that_is_not_installed_is_refused_before_it_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/nosuchplugin/installed*' => Http::response(['data' => ['plugin' => 'nosuchplugin', 'installed' => false]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:245
            'engine.example.com/api/projects/wpsite/wp/themes/nosuchtheme/installed*' => Http::response(['data' => ['theme' => 'nosuchtheme', 'installed' => false]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:86
        // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79 (the CA shows the refusal's `message`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/nosuchplugin/update")
            ->assertStatus(404)
            ->assertJsonPath('message', "The plugin 'nosuchplugin' is not installed.");
        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:83
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/themes/nosuchtheme/update")
            ->assertStatus(404)
            ->assertJsonPath('message', "The theme 'nosuchtheme' is not installed.");

        Queue::assertNothingPushed();
        $this->assertSame(0, WordPressAsyncStatus::query()->count());
    }

    public function test_update_theme_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:245
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes/astra/installed*' => Http::response(['data' => ['theme' => 'astra', 'installed' => true]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:83
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/themes/astra/update")
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->action === RunWordPressActionJob::THEME_UPDATE
            && $job->finishedType === 'user.instance.theme.update_finished'
            && $job->itemName === 'astra');
    }

    public function test_install_theme_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:245
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes/astra/installed*' => Http::response(['data' => ['theme' => 'astra', 'installed' => false]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73 (`POST themes/new/{slug}/install`, no body)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/themes/new/astra/install")
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->action === RunWordPressActionJob::THEME_INSTALL
            && $job->finishedType === 'user.instance.theme.install_finished'
            && $job->payload['slug'] === 'astra');
    }

    public function test_delete_plugin_returns_the_refreshed_plugin_list(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Delete asks first whether WordPress has the plugin.
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244 -> WpPluginController::installed
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/installed*' => Http::response(['data' => ['plugin' => 'akismet', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:471 → WpPluginController::destroy,
            // 200 `{data:{plugin,message}}`.
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet' => Http::response(['data' => ['plugin' => 'akismet', 'message' => "Success: Deleted plugin 'akismet'."]]),
            // The refreshed list the old panel returned (`PluginCollection::fromRemoteApp`).
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => []]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91 (`response.data.data` is the new plugin list)
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/akismet")
            ->assertOk()
            ->assertJsonPath('data', []);

        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/wp/plugins/akismet'));
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/wp/plugins'));
    }

    /**
     * A plugin that breaks the site when loaded has its files deleted without its uninstall, and the Engine appends
     * WP-CLI's failure: a PHP fatal with its stack trace (the wp-cli phar's paths, the account's home path), which
     * must not reach the Client Area as a success.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('uninstallFailures')]
    public function test_a_delete_whose_uninstall_did_not_run_is_a_422_with_a_plain_sentence(string $failure, string $reason): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244 -> WpPluginController::installed
            'engine.example.com/api/projects/wpsite/wp/plugins/broken/installed*' => Http::response(['data' => ['plugin' => 'broken', 'installed' => true]]),
            // Engine: core/app/System/Project/PhpHosting/WordPress/Plugins.php:167 -> Plugins::deleteWithoutUninstall (WP-CLI's failure appended)
            'engine.example.com/api/projects/wpsite/wp/plugins/broken' => Http::response(['data' => ['plugin' => 'broken', 'message' => "Plugin 'broken' was deleted, but its uninstall did not run: ".$failure]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => []]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        $response = $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/wordpress/plugins/broken");

        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        $response->assertStatus(422)
            ->assertJsonPath('data', [])
            ->assertJsonPath('message', "The plugin 'broken' was deleted, but its uninstall did not run, so settings it keeps may be left behind. ".$reason)
            ->assertJsonPath('errors.plugin.0', "The plugin 'broken' was deleted, but its uninstall did not run, so settings it keeps may be left behind. ".$reason);
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('phar:', $body);
        $this->assertStringNotContainsString('/home/', $body);
        $this->assertStringNotContainsString('Stack trace', $body);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function uninstallFailures(): array
    {
        return [
            'another plugin throws on init' => [
                "Fatal error: Uncaught Error: boom on init in /home/wpsite/example.com/public_html/wp-content/plugins/boom/boom.php:6\n"
                ."Stack trace:\n#0 /home/wpsite/example.com/public_html/wp-includes/class-wp-hook.php(324): WP_CLI\\Runner->{closure}()\n"
                ."#1 phar:///opt/wp-cli.phar/vendor/wp-cli/wp-cli/php/WP_CLI/Runner.php(1349): require('...')\n#2 {main}\n"
                ."  thrown in /home/wpsite/example.com/public_html/wp-content/plugins/boom/boom.php on line 6\n"
                .'Error: There has been a critical error on this website.',
                'The plugin "boom" caused an error. Fix or remove it, then try again.',
            ],
            'a warning that names the wp-cli phar' => [
                "Warning: include(phar:///opt/wp-cli.phar/php/commands/plugin.php): Failed to open stream\nError: Could not uninstall.",
                'The server ran into an internal error. Please try again later or contact support.',
            ],
        ];
    }

    public function test_core_update_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '6.6'])
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->action === RunWordPressActionJob::CORE_UPDATE
            && $job->payload['version'] === '6.6');
    }

    /**
     * A version wordpress.org does not offer is refused before it is queued.
     */
    public function test_a_core_update_to_a_version_wordpress_org_does_not_offer_is_refused(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // External: https://codex.wordpress.org/WordPress.org_API (api.wordpress.org/core/version-check/1.7/; the panel's version list)
            'api.wordpress.org/*' => Http::response(['offers' => [['version' => '6.6'], ['version' => '6.5.5']]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43 (the refusal message)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '99.9'])
            ->assertStatus(422)
            ->assertJsonPath('errors.version.0', \PanelAlpha\ClientArea\Http\Requests\Project\InstallWordPressRequest::VERSION_NOT_OFFERED);
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '../../x'])
            ->assertStatus(422);
        Queue::assertNothingPushed();

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '6.5.5'])
            ->assertStatus(202);
        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->payload['version'] === '6.5.5');
    }

    public function test_wordpress_actions_require_authentication(): void
    {
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76 (the CA calls the action authenticated)
        $this->putJson('/api/projects/1/wordpress/plugins/akismet/activate')->assertUnauthorized();
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (the CA calls the update authenticated)
        $this->putJson('/api/projects/1/wordpress/update')->assertUnauthorized();
    }

    /**
     * @return array<string, array{list<array<string, mixed>>}>
     */
    public static function tasksThatHoldTheProject(): array
    {
        return [
            'its backup' => [[['job_type' => 'App\\Jobs\\CreateBackup', 'username' => 'wpsite', 'details' => []]]],
            'a copy made from it' => [[['job_type' => 'App\\Jobs\\CopyProject', 'username' => 'copy', 'details' => ['source' => 'wpsite']]]],
            'a staging copy made from it' => [[['job_type' => 'App\\Jobs\\CreateStaging', 'username' => 'wpsite-staging', 'details' => ['source' => 'wpsite']]]],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tasksThatHoldTheProject')]
    public function test_a_core_update_on_a_busy_project_is_refused_and_not_queued(array $tasks): void
    {
        $application = $this->application($user = User::factory()->create(), $tasks);

        $this->assertCoreUpdateRefused($user, $application, EngineText::SAFE_REFUSAL);
    }

    public function test_a_core_update_on_a_project_still_being_installed_is_refused_and_not_queued(): void
    {
        $application = $this->application($user = User::factory()->create());
        $application->update(['status' => 'pending']);

        $this->assertCoreUpdateRefused($user, $application, DeployState::INSTALLATION_IN_PROGRESS);
    }

    public function test_a_core_update_beside_another_projects_work_is_queued(): void
    {
        Queue::fake();
        $application = $this->application($user = User::factory()->create(), [
            ['job_type' => 'App\\Jobs\\CreateBackup', 'username' => 'other', 'details' => []],
            ['job_type' => 'App\\Jobs\\IssueCertificate', 'username' => 'wpsite', 'details' => []],
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '6.6'])->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class);
    }

    private function assertCoreUpdateRefused(User $user, Application $application, string $message): void
    {
        Queue::fake();

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:161 (the refusal's message)
        $refused = $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '6.6', 'create_backup' => true])->assertStatus(409);

        $this->assertStringContainsString($message, (string) $refused->getContent());
        Queue::assertNothingPushed();
        $this->assertSame(0, WordPressAsyncStatus::query()->where('application_id', $application->id)->count());
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }
}
