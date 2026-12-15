<?php

namespace Tests\Feature\Legacy\User\Instance\Wordpress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's WordPress plugin tests. The CA calls `/api/instances/...`,
 * which axios rewrites to `/api/projects/...` in single-server mode.
 */
class WordpressPluginsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private string $pluginName = 'jetpack';

    private function wordpressApplication(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        // WordPress endpoints require a detected WordPress project.
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    public function test_list_wordpress_plugins(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => [
            ['name' => 'jetpack', 'status' => 'active', 'version' => '13.0', 'update' => 'none', 'update_version' => null],
        ]])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/plugins")
            ->assertStatus(200)
            ->assertJsonStructure(['data']);

        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_contains($request->url(), '/wp/plugins')
            && ($request['skip_plugins'] ?? null) == 1);
    }

    public function test_activate_plugin(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:339
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins/jetpack/activate' => Http::response(['data' => []])]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/{$this->pluginName}/activate")
            ->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_deactivate_plugin(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        Http::fake([
            // WordPress has the plugin.
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/jetpack/installed*' => Http::response(['data' => ['plugin' => 'jetpack', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:381
            'engine.example.com/api/projects/wpsite/wp/plugins/jetpack/deactivate' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/{$this->pluginName}/deactivate")
            ->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_update_plugin(): void
    {
        // The update is queued (202), so the test asserts the dispatched job.
        Queue::fake();

        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244 (the update reads it first)
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins/'.$this->pluginName.'/installed*' => Http::response(['data' => ['plugin' => $this->pluginName, 'installed' => true]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:86
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:86
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/{$this->pluginName}/update")
            ->assertStatus(202)
            ->assertJson(['success' => true]);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->action === RunWordPressActionJob::PLUGIN_UPDATE
            && $job->finishedType === 'user.instance.plugin.update_finished');
    }

    public function test_delete_plugin(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        Http::fake([
            // WordPress has the plugin.
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/jetpack/installed*' => Http::response(['data' => ['plugin' => 'jetpack', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:471
            'engine.example.com/api/projects/wpsite/wp/plugins/jetpack' => Http::response(['data' => ['plugin' => 'jetpack', 'message' => "Success: Deleted plugin 'jetpack'."]]),
            // The refreshed plugin list.
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => []]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/{$this->pluginName}")
            ->assertStatus(200);

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/wp/plugins/jetpack'));
    }

    public function test_search_plugins(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:136
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins/search*' => Http::response(['data' => [
            ['name' => 'Hello Dolly', 'slug' => 'hello-dolly', 'rating' => 90, 'active_installs' => 1000000, 'short_description' => 'A plugin', 'tested' => '6.6'],
        ]])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:65
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:65
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/plugins/new/search/hello")
            ->assertStatus(200)
            ->assertJsonStructure(['data']);
    }

    public function test_install_plugin(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins/jetpack/installed*' => Http::response(['data' => ['plugin' => 'jetpack', 'installed' => false]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/{$this->pluginName}/install")
            ->assertStatus(202)
            ->assertJson(['success' => true]);

        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->action === RunWordPressActionJob::PLUGIN_INSTALL
            && $job->payload['slug'] === $this->pluginName);
    }
}
