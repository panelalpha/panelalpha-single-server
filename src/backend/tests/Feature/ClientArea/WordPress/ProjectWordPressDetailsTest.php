<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Events\EngineProjectsSynced;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The General page's Installation card shows "Not Installed" unless the
 * project answer carries the WordPress version (`version`), the core versions
 * it can be updated to (`update_details.available_updates`) and the plugin
 * list (`plugin_details`, WooCommerce's version): the CA builds
 * `status.wordpress`, `status.wordpress_available` and `status.woocommerce`
 * from them (`InstanceResource` in `Instances.js`; `InstallationInfoCard.vue`).
 * The single project answer reads them from the cache a queued refresh fills;
 * it never calls the Engine itself, and the list never carries
 * them.
 */
final class ProjectWordPressDetailsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function wordpressApplication(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    private function fakeWordPress(string $version = '6.5', array $updates = ['6.6'], array $plugins = []): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:112 (a list)
            'engine.example.com/api/projects/wpsite/wp/core/updates*' => Http::response(['data' => array_map(
                static fn (string $v): array => ['version' => $v, 'update_type' => 'minor', 'package_url' => 'https://x'],
                $updates,
            )]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => $version, 'state' => 'installed']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => $plugins]),
        ]);
    }

    private function queuedRefreshes(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%RefreshProjectWordPressJob%')->count();
    }

    public function test_a_first_view_queues_the_refresh_and_calls_no_engine_endpoint(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:17 (status.wordpress, the card's default until the refresh ran)
        $project->assertJsonPath('data.version', null);
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/wp/'));
        $this->assertSame(1, $this->queuedRefreshes());
    }

    public function test_after_the_refresh_the_project_carries_version_updates_and_plugins(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        $this->fakeWordPress('6.5', ['6.6', '6.5.1'], [
            ['name' => 'woocommerce', 'title' => 'WooCommerce', 'status' => 'active', 'update' => 'available', 'version' => '9.0', 'update_version' => '9.1'],
        ]);

        RefreshProjectWordPressJob::dispatchSync($application->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:17 (status.wordpress)
        $project->assertJsonPath('data.version', '6.5');
        // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:26 (update_details.available_updates -> status.wordpress_available)
        $project->assertJsonPath('data.update_details.available_updates', ['6.6', '6.5.1']);
        // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:38 (setPluginsData: the `woocommerce` row)
        $project->assertJsonPath('data.plugin_details.0.name', 'woocommerce');
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:176 (status.woocommerce)
        $project->assertJsonPath('data.plugin_details.0.version', '9.0');
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:177 (status.woocommerce_available)
        $project->assertJsonPath('data.plugin_details.0.update_version', '9.1');
        $this->assertSame(0, $this->queuedRefreshes());
    }

    public function test_stale_facts_are_shown_while_a_refresh_is_queued(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        $this->fakeWordPress('6.5');
        RefreshProjectWordPressJob::dispatchSync($application->id);

        $this->travel(ProjectWordPressDetails::FRESH_SECONDS + 1)->seconds();
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:17 (status.wordpress)
        $project->assertJsonPath('data.version', '6.5');
        $this->assertSame(1, $this->queuedRefreshes());
    }

    public function test_a_failing_engine_read_keeps_the_previous_facts_and_still_backs_off(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        $this->fakeWordPress('6.5');
        RefreshProjectWordPressJob::dispatchSync($application->id);

        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 (any failing read answers a 500)
        Http::fake(['engine.example.com/api/projects/wpsite/wp/*' => Http::response(['message' => 'boom'], 500)]);
        $this->travel(ProjectWordPressDetails::FRESH_SECONDS + 1)->seconds();
        RefreshProjectWordPressJob::dispatchSync($application->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:17 (status.wordpress)
        $project->assertJsonPath('data.version', '6.5');
        $this->assertSame(0, $this->queuedRefreshes(), 'the failed refresh still moved the timestamp, so the view does not queue another');
    }

    public function test_a_project_that_is_not_wordpress_is_left_alone(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_CUSTOM]);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:17 (status.wordpress, not a WordPress project)
        $project->assertJsonPath('data.version', null);
        $this->assertSame(0, $this->queuedRefreshes());
        $this->assertFalse(Cache::has(ProjectWordPressDetails::cacheKey($application)));
    }

    /**
     * The list carries the version the panel already read (it answered
     * `version: null` for every project), but none of the other facts, and
     * it queues no refresh: only the single project answer does.
     */
    public function test_the_list_carries_the_known_version_only_and_queues_no_refresh(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        $this->fakeWordPress('6.5');
        RefreshProjectWordPressJob::dispatchSync($application->id);

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $list = $this->actingAs($user)->getJson('/api/projects')->assertOk();

        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:768 (app.version of a listed project)
        $list->assertJsonPath('data.0.version', '6.5');
        $this->assertSame([], $list->json('data.0.plugin_details'));
        $this->assertNull($list->json('data.0.update_details'));
        $this->assertSame(0, $this->queuedRefreshes());
    }

    public function test_a_sync_queues_the_refresh_of_a_wordpress_project_without_a_cache_entry(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        Http::fake();
        $this->assertSame(0, $this->queuedRefreshes());

        EngineProjectsSynced::dispatch((int) $application->engine_id);

        $this->assertSame(1, $this->queuedRefreshes());
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/wp/'));
    }

    public function test_a_sync_leaves_cached_wordpress_projects_and_other_projects_alone(): void
    {
        $user = User::factory()->create();
        $wordpress = $this->wordpressApplication($user);
        Cache::put(ProjectWordPressDetails::cacheKey($wordpress), ['facts' => [], 'refreshed_at' => now()->getTimestamp()], ProjectWordPressDetails::KEEP_SECONDS);
        Application::query()->create([
            'engine_id' => $wordpress->engine_id,
            'engine_username' => 'appsite',
            'name' => 'appsite',
            'domain' => 'appsite.example.com',
            'status' => 'active',
            'type' => Application::TYPE_CUSTOM,
        ]);
        Http::fake();

        EngineProjectsSynced::dispatch((int) $wordpress->engine_id);

        $this->assertSame(0, $this->queuedRefreshes());
    }

    public function test_a_removed_plugin_leaves_the_project_answer_at_once(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        Cache::put(ProjectWordPressDetails::cacheKey($application), [
            'facts' => [
                'version' => '6.5',
                'available_updates' => ['6.6'],
                'plugins' => [
                    ['name' => 'akismet', 'version' => '5.0'],
                    ['name' => 'woocommerce', 'version' => '9.0'],
                ],
            ],
            'refreshed_at' => now()->getTimestamp(),
        ], ProjectWordPressDetails::KEEP_SECONDS);

        Http::fake([
            // Delete asks first whether WordPress has the plugin.
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244 -> WpPluginController::installed
            'engine.example.com/api/projects/wpsite/wp/plugins/woocommerce/installed*' => Http::response(['data' => ['plugin' => 'woocommerce', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:471 -> WpPluginController::destroy
            'engine.example.com/api/projects/wpsite/wp/plugins/woocommerce' => Http::response(['data' => ['plugin' => 'woocommerce', 'message' => "Success: Deleted plugin 'woocommerce'."]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74 (the list without it)
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => [['name' => 'akismet', 'title' => 'Akismet', 'status' => 'active', 'version' => '5.0', 'update' => 'none']]]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91 (the answer is the refreshed list)
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91 (the plugin table)
        $response = $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/woocommerce")
            ->assertOk();
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91 (setPluginsData: the refreshed rows)
        $response->assertJsonCount(1, 'data');
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91 (the row's name)
        $response->assertJsonPath('data.0.name', 'akismet');

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (the project answer the CA reloads after an action)
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:176 (setPluginsData -> status.woocommerce)
        $project->assertJsonCount(1, 'data.plugin_details');
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:176 (status.woocommerce, the plugin's name)
        $project->assertJsonPath('data.plugin_details.0.name', 'akismet');
        // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:17 (status.wordpress, unchanged by the removal)
        $project->assertJsonPath('data.version', '6.5');
        $this->assertSame(0, $this->queuedRefreshes());
    }

    public function test_a_refresh_that_read_the_engine_before_a_plugin_change_keeps_the_newer_list(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        Cache::put(ProjectWordPressDetails::cacheKey($application), [
            'facts' => ['version' => '6.5', 'available_updates' => [], 'plugins' => []],
            'refreshed_at' => now()->getTimestamp(),
        ], ProjectWordPressDetails::KEEP_SECONDS);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:112 (a list)
            'engine.example.com/api/projects/wpsite/wp/core/updates*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => true, 'version' => '6.5', 'state' => 'installed']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74: the read a refresh that
            // started before the install makes; the install finishes while it is out.
            'engine.example.com/api/projects/wpsite/wp/plugins*' => function () use ($application) {
                app(ProjectWordPressDetails::class)->pluginsChanged($application, [
                    ['name' => 'woocommerce', 'version' => '9.0'],
                ]);

                // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
                return Http::response(['data' => []]);
            },
        ]);

        app(ProjectWordPressDetails::class)->refresh($application);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10 (the project answer the CA reloads after an action)
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:176 (setPluginsData -> status.woocommerce)
        $project->assertJsonCount(1, 'data.plugin_details');
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:176 (status.woocommerce, the plugin's name)
        $project->assertJsonPath('data.plugin_details.0.name', 'woocommerce');
        $this->assertSame(0, $this->queuedRefreshes());
    }

    public function test_the_refresh_stores_that_the_update_check_ran(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        $this->fakeWordPress('6.5', []);

        app(ProjectWordPressDetails::class)->refresh($application);

        $this->assertTrue(app(ProjectWordPressDetails::class)->updatesChecked($application));
        $this->assertTrue(Cache::get(ProjectWordPressDetails::cacheKey($application))['facts']['updates_checked']);
    }

    public function test_a_refresh_that_reads_wordpress_installed_clears_a_failed_install(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::FAILED,
            'error' => 'The Engine rejected the request.',
            'params' => ['admin_password' => 'x'],
        ]);
        $this->fakeWordPress('6.5', []);

        app(ProjectWordPressDetails::class)->refresh($application);

        $install = WordPressInstall::query()->where('application_id', $application->id)->firstOrFail();
        $this->assertSame('finished', $install->status);
        $this->assertNull($install->error);
    }

    public function test_the_refresh_stores_that_a_core_that_cannot_be_checked_was_not_checked(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 (the database is down)
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['installed' => false, 'version' => '6.5', 'state' => 'db_unreachable']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => []]),
        ]);

        app(ProjectWordPressDetails::class)->refresh($application);

        $this->assertFalse(app(ProjectWordPressDetails::class)->updatesChecked($application));
        $this->assertSame([], Cache::get(ProjectWordPressDetails::cacheKey($application))['facts']['available_updates']);
    }

    public function test_updates_checked_is_null_without_a_cache_or_for_old_facts(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        $details = app(ProjectWordPressDetails::class);

        $this->assertNull($details->updatesChecked($application));

        Cache::put(ProjectWordPressDetails::cacheKey($application), [
            'facts' => ['version' => '6.5', 'available_updates' => [], 'plugins' => []],
            'refreshed_at' => now()->getTimestamp(),
        ], ProjectWordPressDetails::KEEP_SECONDS);

        $this->assertNull($details->updatesChecked($application));
    }

    /**
     * A staging still being copied, or whose copy failed, has no WordPress to
     * read: a control panel answers its WP-CLI with a 500 ("WP-CLI returned
     * invalid JSON"), which mailed the admins a connection error. Neither the
     * project page nor a queued refresh reads it; its watcher does once the
     * copy is done.
     */
    public function test_a_staging_being_copied_or_failed_is_not_read(): void
    {
        $user = User::factory()->create();
        $parent = $this->wordpressApplication($user);
        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'wpsite-staging',
            'domain' => 'staging.wpsite.example.com',
            'status' => 'pending',
            'type' => Application::TYPE_WORDPRESS,
            'staging_of_id' => $parent->id,
            'staging_creating_at' => now(),
        ]);
        Http::fake();

        RefreshProjectWordPressJob::dispatchSync($staging->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs($user)->getJson('/api/projects/'.$staging->id)->assertOk();
        $this->assertSame(0, $this->queuedRefreshes());

        $staging->forceFill(['status' => 'failed', 'staging_creating_at' => null, 'staging_create_failed_at' => now()])->save();
        RefreshProjectWordPressJob::dispatchSync($staging->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs($user)->getJson('/api/projects/'.$staging->id)->assertOk();
        $this->assertSame(0, $this->queuedRefreshes());

        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/wpsite-staging/wp/'));

        // A finished copy is read like any other site.
        $staging->forceFill(['status' => 'active', 'staging_create_failed_at' => null])->save();
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs($user)->getJson('/api/projects/'.$staging->id)->assertOk();
        $this->assertSame(1, $this->queuedRefreshes());
    }
}
