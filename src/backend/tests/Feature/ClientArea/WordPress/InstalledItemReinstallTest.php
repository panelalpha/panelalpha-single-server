<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * An install of a plugin or theme WordPress already has is refused before it
 * is queued: `wp plugin install <slug>` without `--force` changes nothing, yet
 * the request answered 202 and the item's row showed a pending install until
 * the queued job reached it. `force` (reinstall over the copy) and `activate`
 * (the one-click WooCommerce install of a plugin that may be present but off)
 * still queue.
 */
class InstalledItemReinstallTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function application(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    private function fakeInstalled(bool $plugin, bool $theme): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/classic-editor/installed*' => Http::response(['data' => ['plugin' => 'classic-editor', 'installed' => $plugin]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:245
            'engine.example.com/api/projects/wpsite/wp/themes/twentytwentyfive/installed*' => Http::response(['data' => ['theme' => 'twentytwentyfive', 'installed' => $theme]]),
        ]);
    }

    public function test_an_install_of_a_plugin_or_theme_wordpress_has_is_refused_and_leaves_no_pending_row(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeInstalled(plugin: true, theme: true);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/classic-editor/install")
            ->assertStatus(409)
// CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79 (the CA shows the refusal's `message`)
            ->assertJsonPath('message', "The plugin 'classic-editor' is already installed.");
        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73
            ->postJson("/api/projects/{$application->id}/wordpress/themes/new/twentytwentyfive/install")
            ->assertStatus(409)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
            ->assertJsonPath('message', "The theme 'twentytwentyfive' is already installed.");

        Queue::assertNothingPushed();
        $this->assertSame(0, WordPressAsyncStatus::query()->where('application_id', $application->id)->count());
    }

    public function test_a_forced_or_activating_install_of_a_present_plugin_is_still_queued(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeInstalled(plugin: true, theme: true);

        foreach ([['force' => true], ['activate' => true]] as $body) {
            // The first install is over: a pending one refuses the next.
            WordPressAsyncStatus::query()->delete();
            $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
                ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/classic-editor/install", $body)
                ->assertStatus(202);
        }
        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73
            ->postJson("/api/projects/{$application->id}/wordpress/themes/new/twentytwentyfive/install", ['force' => true])
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, 3);
    }

    public function test_an_install_of_a_missing_plugin_or_theme_is_queued(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeInstalled(plugin: false, theme: false);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/classic-editor/install")
            ->assertStatus(202);
        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73
            ->postJson("/api/projects/{$application->id}/wordpress/themes/new/twentytwentyfive/install")
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, 2);
    }

    public function test_an_engine_that_cannot_answer_leaves_the_install_to_the_queue(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake(['engine.example.com/api/projects/wpsite/wp/*' => fn () => throw new ConnectionException('down')]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/classic-editor/install")
            ->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, 1);
    }
}
