<?php

namespace Tests\Feature\Legacy\User\Instance\Wordpress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Leftover async statuses must not show as ghost plugins, and deactivating a
 * plugin missing from WordPress must not fail.
 *
 * The list drops and deletes a failed ghost row once it is older than the time
 * a failed install stays listed, and appends pending or in-progress rows; deactivate and delete ask the Engine whether WordPress has
 * the plugin (`GET wp/plugins/{p}/installed`) and delete the stale row.
 */
class WordpressGhostPluginsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function wordpressApplication(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        // WordPress endpoints require a detected WordPress project.
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    private function ghostSlug(): string
    {
        return 'ewww-image-optimizer-ghost-'.uniqid('', true);
    }

    /**
     * A `WordPressAsyncStatus` row for one action/status pair.
     *
     * @param  array<string, string>  $asyncStatus  action => status
     */
    private function createGhostAsync(Application $application, string $slug, array $asyncStatus): WordPressAsyncStatus
    {
        $action = (string) array_key_first($asyncStatus);
        $status = (string) $asyncStatus[$action];

        return WordPressAsyncStatus::query()->create([
            'application_id' => $application->id,
            'type' => WordPressAsyncStatus::PLUGIN,
            'name' => $slug,
            'action' => $action,
            'status' => $status,
        ]);
    }

    /**
     * @param  mixed  $payload
     * @return list<string>
     */
    private function pluginNamesFromListPayload($payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        $plugins = isset($payload['data']) && is_array($payload['data'])
            ? $payload['data']
            : $payload;

        return collect($plugins)->pluck('name')->filter()->values()->all();
    }

    public function test_list_drops_failed_ghost_plugin_async_status(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        $slug = $this->ghostSlug();
        $this->createGhostAsync($application, $slug, ['install' => 'failed'])
            ->forceFill(['updated_at' => now()->subSeconds(WordPressAsyncStatus::FAILED_INSTALL_SHOWN_SECONDS + 60)])
            ->saveQuietly();

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => []])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
        $response = $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/plugins");

        $response->assertStatus(200);
        // The Engine list does not carry the ghost.
        $this->assertNotContains($slug, $this->pluginNamesFromListPayload($response->json('data')));

        $this->assertFalse(WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', WordPressAsyncStatus::PLUGIN)
            ->where('name', $slug)
            ->exists());
    }

    public function test_list_keeps_pending_install_async_status(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        $slug = $this->ghostSlug();
        $this->createGhostAsync($application, $slug, ['install' => 'pending']);

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => []])]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
        $response = $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/plugins");

        $response->assertStatus(200);

        $this->assertTrue(WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', WordPressAsyncStatus::PLUGIN)
            ->where('name', $slug)
            ->exists());

        $this->assertContains($slug, $this->pluginNamesFromListPayload($response->json('data')));
        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:17
        $response->assertJsonPath('data.0.async_status', ['install' => 'pending']);
    }

    public function test_deactivate_missing_plugin_returns_success_and_clears_async(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        $slug = $this->ghostSlug();
        $this->createGhostAsync($application, $slug, ['install' => 'failed']);

        // A missing plugin is never deactivated in WP-CLI (no stub for it: a stray request fails the test).
        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
        Http::fake(["engine.example.com/api/projects/wpsite/wp/plugins/{$slug}/installed*" => Http::response(['data' => ['plugin' => $slug, 'installed' => false]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
        $response = $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/{$slug}/deactivate");

        // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:81
        $response->assertStatus(200)->assertJson(['success' => true]);

        $this->assertFalse(WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', WordPressAsyncStatus::PLUGIN)
            ->where('name', $slug)
            ->exists());
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/deactivate'));
    }

    public function test_activate_missing_plugin_returns_validation_error(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        $slug = $this->ghostSlug();

        // The Engine's 422 for a missing plugin is the panel's answer.
        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:339
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins/*' => Http::response(['message' => 'Plugin not found.'], 422)]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76
        $response = $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/{$slug}/activate");

        $response->assertStatus(422);
    }

    public function test_delete_missing_plugin_clears_async_status(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        $slug = $this->ghostSlug();
        $this->createGhostAsync($application, $slug, ['install' => 'failed']);

        // A missing plugin is never deleted in WP-CLI (no stub for the DELETE: a stray request fails the test).
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            "engine.example.com/api/projects/wpsite/wp/plugins/{$slug}/installed*" => Http::response(['data' => ['plugin' => $slug, 'installed' => false]]),
            // The refreshed plugin list.
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => []]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:91
        $response = $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/plugins/{$slug}");

        $response->assertStatus(200);

        $this->assertFalse(WordPressAsyncStatus::query()
            ->where('application_id', $application->id)
            ->where('type', WordPressAsyncStatus::PLUGIN)
            ->where('name', $slug)
            ->exists());
        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
    }
}
