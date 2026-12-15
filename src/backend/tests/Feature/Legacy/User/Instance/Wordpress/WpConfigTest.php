<?php

namespace Tests\Feature\Legacy\User\Instance\Wordpress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's WP_TEMP_DIR set-then-read test, through the config routes
 * (`GET/POST /api/projects/{id}/wordpress/config`).
 */
class WpConfigTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function wordpressApplication(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        // WordPress endpoints require a detected WordPress project.
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    public function test_create_wp_temp_dir_config(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        $value = "dirname(__FILE__) . '/wp-content/temp/'";

        // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
        // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
        // Before the add wp-config.php has no WP_TEMP_DIR (an add of a name it has is refused), after it it does.
        $added = false;
        Http::fake([
            'engine.example.com/api/projects/wpsite/wp/config/WP_TEMP_DIR' => function () use (&$added, $value) {
                $added = true;

                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
                return Http::response(['data' => ['constant' => 'WP_TEMP_DIR', 'value' => $value]]);
            },
            'engine.example.com/api/projects/wpsite/wp/config*' => function () use (&$added, $value) {
                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
                return Http::response(['data' => $added ? [['name' => 'WP_TEMP_DIR', 'value' => $value, 'type' => 'constant']] : []]);
            },
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:29
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:29
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/config", [
                'name' => 'WP_TEMP_DIR',
                'value' => $value,
                'type' => 'constant',
            ])
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:20
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/ConfigsTable.vue:50
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/config")
            ->assertStatus(200)
            ->assertJsonPath('data.0.name', 'WP_TEMP_DIR')
            ->assertJsonPath('data.0.value', $value)
            ->assertJsonPath('data.0.type', 'constant');

        // The write reached the Engine as the constant the read returns.
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/wp/config/WP_TEMP_DIR')
            && $request['value'] === $value
            && $request['type'] === 'constant');
    }
}
