<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A forced install of a plugin or theme WordPress already has is queued. A
 * delete while it is queued or running would answer success, and the install
 * would put the item back a few seconds later, so the delete is refused as it
 * is for an item that is not installed yet.
 */
class DeleteDuringForcedReinstallTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_deleting_a_plugin_while_its_forced_reinstall_is_queued_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngineWordPressCore('wpsite');
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/classic-widgets/installed*' => Http::response(['data' => ['plugin' => 'classic-widgets', 'installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => [
                ['name' => 'classic-widgets', 'status' => 'inactive', 'update' => 'none', 'version' => '0.3', 'title' => 'Classic Widgets'],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:471 -> WpPluginController::destroy
            'engine.example.com/api/projects/wpsite/wp/plugins/classic-widgets*' => Http::response(['data' => ['message' => "Plugin 'classic-widgets' deleted."]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71 (`POST plugins/new/{slug}/install`)
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/classic-widgets/install", ['force' => true])->assertStatus(202);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/classic-widgets")
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79
            ->assertJsonPath('message', "The plugin 'classic-widgets' is still being installed. Delete it when the install has finished.");

        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
    }

    public function test_deleting_a_theme_while_its_forced_reinstall_is_queued_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 -> WpCoreController::status
        $this->fakeEngineWordPressCore('wpsite');
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> WpThemeController::index
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes?*' => Http::response(['data' => [
            ['name' => 'twentytwentyfour', 'status' => 'active'],
            ['name' => 'twentytwentyfive', 'status' => 'inactive'],
        ]])]);
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:427 -> WpThemeController::destroy
        Http::fake(['engine.example.com/api/projects/wpsite/wp/themes/twentytwentyfive*' => Http::response(['data' => ['message' => "Theme 'twentytwentyfive' deleted."]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73 (`POST themes/new/{slug}/install`)
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/themes/new/twentytwentyfive/install", ['force' => true])->assertStatus(202);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:88
            ->deleteJson("/api/projects/{$application->id}/wordpress/themes/twentytwentyfive")
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
            ->assertJsonPath('message', "The theme 'twentytwentyfive' is still being installed. Delete it when the install has finished.");

        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
    }

    private function wordPressSite(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }
}
