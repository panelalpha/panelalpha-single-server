<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Parallel maintenance switches race inside WP-CLI, so a switch while another
 * of the project runs is the busy 409 and leaves the Engine alone.
 */
class MaintenanceSwitchBusyTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_switch_while_another_runs_is_the_busy_409(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);
        // Engine: core/app/Http/Controllers/User/Wp/WpMaintenanceController.php:60
        Http::fake(['engine.example.com/api/projects/wpsite/wp/maintenance*' => Http::response(['data' => ['enabled' => true]])]);

        $running = Cache::lock('wordpress-maintenance:'.$application->id, 120);
        $this->assertTrue($running->get());

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
            ->putJson("/api/projects/{$application->id}/wordpress/maintenance-mode", ['status' => true])
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue:149
            ->assertJsonPath('message', 'The project is busy with another operation. Please try again later.');

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/wp/maintenance'));

        $running->release();

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
            ->putJson("/api/projects/{$application->id}/wordpress/maintenance-mode", ['status' => true])
            ->assertOk();
    }
}
