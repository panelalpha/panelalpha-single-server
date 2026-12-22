<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\WordPressService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A Debug Mode switch reads wp-config.php and writes up to three constants one by one. Switches of one project take
 * turns, with each other and with the wp-config editor, so the constants stay a consistent set and a switch off
 * removes what the switch before it added.
 */
final class DebugModeSwitchRaceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private User $user;

    private Application $site;

    /** @var array<string, string> the site's wp-config.php */
    private array $constants = ['WP_DEBUG' => 'false'];

    /** @var list<bool> whether the project's wp-config lock was held at each Engine call */
    private array $held = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->user = User::factory()->create();
        $this->site = $this->syncedApplication($this->user, 'wpsite');
        $this->site->update(['type' => Application::TYPE_WORDPRESS]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => function (Request $request) {
                $this->held[] = $this->lockHeld();
                $name = basename((string) parse_url($request->url(), PHP_URL_PATH));
                if ($request->method() === 'DELETE') {
                    unset($this->constants[$name]);
                } else {
                    $this->constants[$name] = (string) $request['value'];
                }

                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
                return Http::response(['data' => ['constant' => $name]]);
            },
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config?*' => function () {
                $this->held[] = $this->lockHeld();

                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
                return Http::response(['data' => array_map(
                    static fn (string $name, string $value): array => ['name' => $name, 'value' => $value, 'type' => 'constant'],
                    array_keys($this->constants),
                    $this->constants,
                )]);
            },
        ]);
    }

    public function test_every_read_and_write_of_a_switch_holds_the_projects_config_lock(): void
    {
        foreach ([true, false] as $status) {
            // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
            $this->actingAs($this->user)->putJson("/api/projects/{$this->site->id}/wordpress/debug-mode", ['status' => $status])->assertOk();
        }

        $this->assertNotSame([], $this->held);
        $this->assertNotContains(false, $this->held);
        $this->assertFalse($this->lockHeld());
    }

    /** A switch that waited its turn read its project before the one it waited for changed it. */
    public function test_a_switch_off_that_waited_removes_what_the_switch_on_before_it_added(): void
    {
        $waiting = Application::query()->findOrFail($this->site->id);
        app(WordPressService::class)->setDebugMode($this->site, true);
        $this->assertSame(['WP_DEBUG' => 'true', 'WP_DEBUG_DISPLAY' => 'false', 'WP_DEBUG_LOG' => 'true'], $this->sorted());
        // The site owner set a log file of their own, so the constants no longer look like the panel's pair.
        $this->constants['WP_DEBUG_LOG'] = '/logs/debug.log';

        app(WordPressService::class)->setDebugMode($waiting, false);

        $this->assertSame(['WP_DEBUG' => 'false'], $this->sorted());
        $this->assertNull($this->site->fresh()?->debug_mode_restore);
    }

    public function test_a_switch_and_a_config_edit_that_wait_too_long_are_refused(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $running = Cache::lock(WordPressService::CONFIG_WRITE_LOCK.$this->site->id, 600);
        $this->assertTrue($running->get());
        $this->actingAs($this->user);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
        $this->putJson("/api/projects/{$this->site->id}/wordpress/debug-mode", ['status' => true])
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue:149
            ->assertJsonPath('message', WordPressService::CONFIG_WRITE_BUSY);
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:34
        $this->putJson("/api/projects/{$this->site->id}/wordpress/config/WP_DEBUG", ['value' => 'true', 'type' => 'constant'])->assertStatus(409);
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:39
        $this->deleteJson("/api/projects/{$this->site->id}/wordpress/config/WP_DEBUG", ['type' => 'constant'])->assertStatus(409);

        $this->assertSame([], $this->held);
        $running->release();
    }

    /**
     * @return array<string, string>
     */
    private function sorted(): array
    {
        $constants = $this->constants;
        ksort($constants);

        return $constants;
    }

    private function lockHeld(): bool
    {
        $probe = Cache::lock(WordPressService::CONFIG_WRITE_LOCK.$this->site->id, 5);
        if (! $probe->get()) {
            return true;
        }
        $probe->release();

        return false;
    }
}
