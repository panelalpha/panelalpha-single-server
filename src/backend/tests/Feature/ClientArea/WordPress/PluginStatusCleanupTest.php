<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Http\Controllers\Project\WordPressController;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\PluginPresenter;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The old panel's cleanup of the panel-side plugin status rows,
 * ported into the controller that owns them (`wordpress_async_status`).
 *
 * Contract:
 * - Old: `PluginCollection::fromRemoteApp` (packages/api/app/Http/Resources/PluginCollection.php:56-64)
 *   deleted a status row whose plugin WordPress did not list unless an
 *   operation was pending/in progress, and pushed those rows onto the list;
 *   `PluginController::deactivate:138-142` and `::destroy:222-231`
 *   (packages/api/app/Http/Controllers/User/Instance/Wordpress/PluginController.php)
 *   skipped WP-CLI for a plugin that is not installed and deleted the row
 *   (`deletePluginAsyncStatus:355-362`); `destroy` also deleted it after a real delete.
 * - CA: the list `packages/client-area/src/router/fetchData.js:145`, it reads
 *   `name` and `async_status.install` (`views/instance/Plugins.vue:688`);
 *   deactivate `src/mixins/PluginsActionsMixin.js:278`, delete `:516`.
 * - Engine: `GET wp/plugins/{p}/installed` → `{data:{plugin, installed}}`
 *   (core/app/Http/Controllers/User/Wp/WpPluginController.php:244).
 */
class PluginStatusCleanupTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function application(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    private function createStatus(Application $application, string $name, string $action, string $status): void
    {
        WordPressAsyncStatus::query()->create([
            'application_id' => $application->id,
            'type' => WordPressAsyncStatus::PLUGIN,
            'name' => $name,
            'action' => $action,
            'status' => $status,
        ]);
    }

    /**
     * @return list<string>
     */
    private function statusNames(Application $application): array
    {
        /** @var list<string> $names */
        $names = WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', WordPressAsyncStatus::PLUGIN)
            ->orderBy('name')
            ->pluck('name')
            ->all();

        return $names;
    }

    public function test_the_list_keeps_listed_and_running_rows_and_drops_finished_ghosts(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // A listed plugin keeps its row whatever its status.
        $this->createStatus($application, 'akismet', 'update', WordPressAsyncStatus::FAILED);
        // Unlisted: finished rows and installs that failed long ago are ghosts, a running install is shown.
        $this->createStatus($application, 'ghost-finished', 'install', WordPressAsyncStatus::FINISHED);
        $this->createStatus($application, 'ghost-failed', 'install', WordPressAsyncStatus::FAILED);
        WordPressAsyncStatus::query()->where('name', 'ghost-failed')
            ->update(['updated_at' => now()->subSeconds(WordPressAsyncStatus::FAILED_INSTALL_SHOWN_SECONDS + 60)]);
        $this->createStatus($application, 'new-running', 'install', WordPressAsyncStatus::IN_PROGRESS);

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => [
            ['name' => 'akismet', 'status' => 'active', 'update' => 'none', 'version' => '5.3'],
        ]])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
        $response = $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/plugins");

        $response->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'akismet')
            ->assertJsonPath('data.0.async_status', ['update' => 'failed'])
            ->assertJsonPath('data.1.name', 'new-running')
            ->assertJsonPath('data.1.async_status', ['install' => 'in_progress'])
            ->assertJsonPath('data.1.application_id', $application->id);

        $this->assertSame(['akismet', 'new-running'], $this->statusNames($application));
    }

    public function test_deactivating_an_installed_plugin_calls_the_engine_and_keeps_its_row(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->createStatus($application, 'akismet', 'update', WordPressAsyncStatus::FINISHED);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/installed*' => Http::response(['data' => ['plugin' => 'akismet', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:381
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/deactivate' => Http::response(['data' => ['plugin' => 'akismet', 'message' => 'Success: Deactivated 1 of 1 plugins.']]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/akismet/deactivate")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && str_contains($request->url(), '/wp/plugins/akismet/installed')
            && str_contains($request->url(), 'skip_plugins=1'));
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/wp/plugins/akismet/deactivate'));
        // The old deactivate kept the row of an installed plugin.
        $this->assertSame(['akismet'], $this->statusNames($application));
    }

    public function test_deleting_an_installed_plugin_deletes_its_row(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->createStatus($application, 'akismet', 'update', WordPressAsyncStatus::PENDING);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/installed*' => Http::response(['data' => ['plugin' => 'akismet', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:471
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet' => Http::response(['data' => ['plugin' => 'akismet', 'message' => "Success: Deleted plugin 'akismet'."]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => []]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/akismet")
            ->assertOk()
            ->assertJsonPath('data', []);

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/wp/plugins/akismet'));
        // Old destroy:231 deleted the row after the delete, a pending one too.
        $this->assertSame([], $this->statusNames($application));
    }

    /**
     * The installed check can answer `false` for a plugin WordPress still lists; the delete used to drop only the
     * status row and answer success while the plugin stayed. The list decides: the plugin is deleted. The must-use
     * check and the delete's own look read it listed; once the Engine deleted it, it is not.
     */
    public function test_a_listed_plugin_the_installed_check_misses_is_still_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->createStatus($application, 'disable-blog', 'install', WordPressAsyncStatus::FINISHED);
        $listed = [['name' => 'disable-blog', 'status' => 'inactive', 'update' => 'none', 'version' => '2.2.0']];
        $deleted = false;

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/disable-blog/installed*' => Http::response(['data' => ['plugin' => 'disable-blog', 'installed' => false]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:471
            'engine.example.com/api/projects/wpsite/wp/plugins/disable-blog' => function () use (&$deleted) {
                $deleted = true;

                // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:471
                return Http::response(['data' => ['plugin' => 'disable-blog', 'message' => "Uninstalled and deleted 'disable-blog' plugin.\nSuccess: Uninstalled 1 of 1 plugins."]]);
            },
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => function () use (&$deleted, $listed) {
                // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
                return Http::response(['data' => $deleted ? [] : $listed]);
            },
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/disable-blog")
            ->assertOk()
            ->assertJsonPath('data', []);

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/wp/plugins/disable-blog'));
        $this->assertSame([], $this->statusNames($application));
    }

    /**
     * Reproduced on an Engine (2.5.3, WP-CLI 2.8.1) with Disable Blog 0.5.6: its uninstall.php exits unless it runs from
     * wp-admin's Delete, so `wp plugin uninstall --deactivate` ends with exit 0 after "Deactivating…", the Engine answers
     * success and the files stay. The plugin still listed is deleted without its uninstall and without
     * loading any plugin, as the Engine deletes one whose uninstall fails, and the answer's list no longer has it.
     */
    public function test_a_plugin_whose_uninstall_exits_early_is_deleted_without_it(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $listed = [['name' => 'disable-blog', 'status' => 'inactive', 'update' => 'none', 'version' => '0.5.6']];
        $deleted = false;

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/disable-blog/installed*' => Http::response(['data' => ['plugin' => 'disable-blog', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:471 (the answer seen on the Engine)
            'engine.example.com/api/projects/wpsite/wp/plugins/disable-blog' => Http::response(['data' => ['plugin' => 'disable-blog', 'message' => "Deactivating 'disable-blog'..."]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run() (`wp plugin delete`)
            'engine.example.com/api/projects/wpsite/wp/command' => function () use (&$deleted) {
                $deleted = true;

                // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run()
                return Http::response(['exit_code' => 0, 'stdout' => "Deleted 'disable-blog' plugin.\nSuccess: Deleted 1 of 1 plugins.", 'stderr' => '']);
            },
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => function () use (&$deleted, $listed) {
                // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
                return Http::response(['data' => $deleted ? [] : $listed]);
            },
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/disable-blog")
            ->assertOk()
            ->assertJsonPath('data', []);

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/wp/command')
            && $request['args'] === ['plugin', 'delete', 'disable-blog', '--skip-plugins', '--skip-themes']);
    }

    /**
     * A plugin WordPress still lists after the delete and its fallback is not answered as deleted: the answer is the
     * refusal with the list, so the Client Area says so and shows the plugin again.
     */
    public function test_a_plugin_still_listed_after_its_delete_is_answered_as_not_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $listed = [['name' => 'disable-blog', 'status' => 'inactive', 'update' => 'none', 'version' => '0.5.6']];

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/disable-blog/installed*' => Http::response(['data' => ['plugin' => 'disable-blog', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:471
            'engine.example.com/api/projects/wpsite/wp/plugins/disable-blog' => Http::response(['data' => ['plugin' => 'disable-blog', 'message' => "Deactivating 'disable-blog'..."]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run() (a folder WordPress cannot remove)
            'engine.example.com/api/projects/wpsite/wp/command' => Http::response(['exit_code' => 1, 'stdout' => '', 'stderr' => "Warning: The 'disable-blog' plugin could not be deleted.\nError: No plugins deleted."]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => $listed]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/disable-blog")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:160 (the alert shows the refusal and the list is read again)
            ->assertJsonPath('message', "The plugin 'disable-blog' is still installed: WordPress did not delete it. Try again, or remove its folder from wp-content/plugins.")
            ->assertJsonPath('data.0.name', 'disable-blog');
    }

    /**
     * A delete sent before the queued install put the plugin in place would delete nothing while the install
     * still brings it back.
     *
     * @return array<string, array{string}>
     */
    public static function runningInstalls(): array
    {
        return ['queued' => [WordPressAsyncStatus::PENDING], 'running' => [WordPressAsyncStatus::IN_PROGRESS]];
    }

    #[DataProvider('runningInstalls')]
    public function test_deleting_a_plugin_whose_install_is_still_running_is_refused(string $status): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->createStatus($application, 'wordpress-seo', 'install', $status);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/wordpress-seo/installed*' => Http::response(['data' => ['plugin' => 'wordpress-seo', 'installed' => false]]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/wordpress-seo")
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79
            ->assertJsonPath('message', "The plugin 'wordpress-seo' is still being installed. Delete it when the install has finished.");

        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
        $this->assertSame(['wordpress-seo'], $this->statusNames($application));
    }

    public function test_deleting_a_plugin_that_was_never_there_is_a_404_like_its_update(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/no-such-plugin/installed*' => Http::response(['data' => ['plugin' => 'no-such-plugin', 'installed' => false]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => []]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // Not in WordPress and no row of a failed install to clear: 404, as an update of the same slug.
        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/no-such-plugin")
            ->assertNotFound()
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:90 (the alert shows the refusal's `message`)
            ->assertJsonPath('message', "The plugin 'no-such-plugin' is not installed.");

        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
    }

    public function test_a_missing_plugin_whose_install_failed_or_went_stale_is_cleaned_up(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->createStatus($application, 'failed-one', 'install', WordPressAsyncStatus::FAILED);
        $this->createStatus($application, 'stale-one', 'install', WordPressAsyncStatus::PENDING);
        WordPressAsyncStatus::query()->where('name', 'stale-one')->toBase()
            ->update(['updated_at' => now()->subSeconds(RunWordPressActionJob::TIMEOUT_SECONDS + 60)]);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/*/installed*' => Http::response(['data' => ['installed' => false]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => []]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        foreach (['failed-one', 'stale-one'] as $plugin) {
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
            $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/wordpress/plugins/{$plugin}")->assertOk();
        }

        $this->assertSame([], $this->statusNames($application));
    }

    public function test_a_malformed_installed_answer_keeps_the_wp_cli_call(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->createStatus($application, 'akismet', 'install', WordPressAsyncStatus::FAILED);

        Http::fake([
            // Defensive (not an Engine shape): no boolean `installed`, so the
            // panel cannot tell the plugin is missing.
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/installed*' => Http::response(['data' => ['plugin' => 'akismet']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:381
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/deactivate' => Http::response(['data' => ['plugin' => 'akismet', 'message' => 'Success: Deactivated 1 of 1 plugins.']]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/akismet/deactivate")
            ->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/wp/plugins/akismet/deactivate'));
        $this->assertSame(['akismet'], $this->statusNames($application));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function writeFailures(): array
    {
        return [
            'connection error' => ['connection', 503],
            'engine 5xx' => ['5xx', 502],
        ];
    }

    #[DataProvider('writeFailures')]
    public function test_a_failed_deactivate_bubbles_and_keeps_the_row(string $failure, int $status): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->createStatus($application, 'akismet', 'install', WordPressAsyncStatus::FAILED);

        Http::fake([
            // The load answers; the write fails (a hiccup at the write).
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/installed*' => Http::response(['data' => ['plugin' => 'akismet', 'installed' => true]]),
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/deactivate' => $failure === 'connection'
                ? fn () => throw new ConnectionException('down')
                // Engine: core/app/Http/Controllers/User/Wp/WordPressController.php:23 -> respond (the Engine's error body)
                : Http::response(['message' => 'boom'], 500),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/akismet/deactivate")
            ->assertStatus($status);

        $this->assertSame(['akismet'], $this->statusNames($application));
    }

    /**
     * A pending install whose job never ended (lost, killed) is not listed
     * after STUCK_STATUS_SECONDS.
     */
    public function test_a_pending_install_row_older_than_any_job_is_not_listed(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->createStatus($application, 'fresh-pending', 'install', WordPressAsyncStatus::PENDING);
        $this->createStatus($application, 'stuck-pending', 'install', WordPressAsyncStatus::PENDING);
        WordPressAsyncStatus::query()->where('name', 'stuck-pending')
            ->update(['updated_at' => now()->subSeconds(PluginPresenter::STUCK_STATUS_SECONDS + 60)]);

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => []])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/plugins")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'fresh-pending');
    }

    /** A must-use plugin (the panel's own connector) cannot be removed or disabled; nothing is sent. */
    public function test_a_must_use_plugin_is_neither_removed_nor_disabled(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => [
                ['name' => 'controlpanel-connector', 'status' => 'must-use', 'update' => 'none', 'version' => '1.0'],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/controlpanel-connector/installed*' => Http::response(['data' => ['plugin' => 'controlpanel-connector', 'installed' => true]]),
        ]);

        $message = sprintf(WordPressController::MUST_USE_REFUSAL, 'controlpanel-connector');
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/controlpanel-connector")
            ->assertStatus(422)
            ->assertJsonPath('errors.plugin.0', $message);
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
        // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/controlpanel-connector/deactivate")
            ->assertStatus(422)
            ->assertJsonPath('errors.plugin.0', $message);

        Http::assertNotSent(fn ($request): bool => in_array($request->method(), ['DELETE', 'POST'], true));
    }

    /**
     * WP-CLI's `plugin activate` and `plugin is-installed` do not see a
     * must-use plugin, so Activate and Update say what it is and no update is queued.
     */
    public function test_a_must_use_plugin_is_neither_activated_nor_updated(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $notFound = "Warning: The 'controlpanel-connector' plugin could not be found.\nError: No plugins activated.";

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => [
                ['name' => 'controlpanel-connector', 'status' => 'must-use', 'update' => 'none', 'version' => '1.0'],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244 -> WpPluginController::installed (`wp plugin is-installed` misses a must-use plugin)
            'engine.example.com/api/projects/wpsite/wp/plugins/controlpanel-connector/installed*' => Http::response(['data' => ['plugin' => 'controlpanel-connector', 'installed' => false]]),
            // Engine: core/app/Http/Controllers/User/Wp/WordPressController.php:41 -> WordPressController::respond (WP-CLI's failure under `plugin`)
            'engine.example.com/api/projects/wpsite/wp/plugins/controlpanel-connector/activate' => Http::response(['message' => $notFound, 'errors' => ['plugin' => [$notFound]]], 422),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-53 (the CA shows the refusal from the `errors` bag)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/controlpanel-connector/activate")
            ->assertStatus(422)
            ->assertJsonPath('errors.plugin.0', 'Plugin "controlpanel-connector" is a must-use plugin: WordPress always loads it, so it is always active.');
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:86
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-53 (the CA shows the refusal from the `errors` bag)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/controlpanel-connector/update")
            ->assertStatus(422)
            ->assertJsonPath('errors.plugin.0', 'Plugin "controlpanel-connector" is a must-use plugin: WordPress does not update it, it is updated with whatever put it in place, such as your hosting panel.');

        Queue::assertNothingPushed();
        $this->assertSame([], $this->statusNames($application));
    }

    /**
     * An Engine whose installed check sees the must-use plugin accepts its update as a queued job that fails a few
     * seconds later, so Update is refused before anything is queued, as Deactivate and Delete are.
     */
    public function test_a_must_use_plugin_the_installed_check_sees_is_not_updated_either(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => [
                ['name' => 'controlpanel-connector', 'status' => 'must-use', 'update' => 'none', 'version' => '1.0'],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244 -> WpPluginController::installed
            'engine.example.com/api/projects/wpsite/wp/plugins/controlpanel-connector/installed*' => Http::response(['data' => ['plugin' => 'controlpanel-connector', 'installed' => true]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:86
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-53 (the CA shows the refusal from the `errors` bag)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/controlpanel-connector/update")
            ->assertStatus(422)
            ->assertJsonPath('errors.plugin.0', sprintf(WordPressController::MUST_USE_UPDATE, 'controlpanel-connector'));

        Queue::assertNothingPushed();
        $this->assertSame([], $this->statusNames($application));
    }
}
