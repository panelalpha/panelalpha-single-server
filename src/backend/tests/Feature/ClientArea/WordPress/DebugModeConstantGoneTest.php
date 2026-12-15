<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The wp-config editor can delete the constants Debug Mode added, so switching
 * Debug Mode off skips a constant that is already gone.
 *
 * @see packages/client-area/src/views/instance/advanced/DeveloperSettings.vue
 */
class DebugModeConstantGoneTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_switching_off_after_the_log_constant_was_deleted_in_the_editor_succeeds(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['debug_mode_restore' => ['WP_DEBUG_DISPLAY' => null, 'WP_DEBUG_LOG' => null]])->save();
        $gone = "Error: The constant 'WP_DEBUG_LOG' is not defined in the 'wp-config.php' file.";
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:309 (the wp-cli answer)
            'engine.example.com/api/projects/wpsite/wp/config/WP_DEBUG_LOG*' => Http::response(['message' => $gone, 'errors' => ['engine' => [$gone]]], 422),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => Http::response(['data' => ['constant' => 'WP_DEBUG', 'value' => 'false']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/debug-mode", ['status' => false])->assertOk();

        $this->assertNull($application->fresh()?->debug_mode_restore);
        $deleted = collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => $request->method() === 'DELETE')
            ->map(fn ($request) => basename((string) parse_url($request->url(), PHP_URL_PATH)))
            ->values()->all();
        $this->assertSame(['WP_DEBUG_DISPLAY', 'WP_DEBUG_LOG'], $deleted);
    }

    public function test_another_refusal_of_the_removal_still_fails_the_switch_off(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['debug_mode_restore' => ['WP_DEBUG_LOG' => null]])->save();
        $other = "Error: The constant 'WP_DEBUG' is not defined in the 'wp-config.php' file.";
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:309 (the wp-cli answer)
            'engine.example.com/api/projects/wpsite/wp/config/WP_DEBUG_LOG*' => Http::response(['message' => $other, 'errors' => ['engine' => [$other]]], 422),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => Http::response(['data' => ['constant' => 'WP_DEBUG', 'value' => 'false']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
        $response = $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/debug-mode", ['status' => false]);

        $this->assertGreaterThanOrEqual(400, $response->status());
        $this->assertSame(['WP_DEBUG_LOG' => null], $application->fresh()?->debug_mode_restore);
    }

    private function application(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }
}
