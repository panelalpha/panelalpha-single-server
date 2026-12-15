<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\WordPressService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Engine's PUT of a constant creates or replaces it, so the add's "not there yet" check and that PUT must not
 * interleave with another add of the project: of parallel adds of one name, the later ones would each pass the
 * check, answer 200 and overwrite the first value.
 */
class WordPressConfigCreateRaceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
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

    public function test_config_create_checks_and_writes_while_holding_the_project_config_lock(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $key = WordPressService::CONFIG_WRITE_LOCK.$application->id;

        $heldAt = [];
        $isHeld = static function () use ($key): bool {
            $probe = Cache::lock($key, 5);
            if (! $probe->get()) {
                return true;
            }
            $probe->release();

            return false;
        };
        $stored = [];

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config?*' => function () use (&$heldAt, &$stored, $isHeld) {
                $heldAt[] = ['list', $isHeld()];

                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
                return Http::response(['data' => $stored]);
            },
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => function ($request) use (&$heldAt, &$stored, $isHeld) {
                $heldAt[] = ['put', $isHeld()];
                $stored[] = ['name' => 'SITE_FLAG', 'value' => $request['value'], 'type' => 'constant'];

                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
                return Http::response(['data' => ['constant' => 'SITE_FLAG', 'value' => $request['value']]]);
            },
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:29 (`{name, value, type}`)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/config", ['name' => 'SITE_FLAG', 'value' => '1', 'type' => 'constant'])
            ->assertOk();

        $this->assertSame([['list', true], ['put', true]], $heldAt, 'the existence check and the PUT run while the project lock is held');
        $this->assertFalse($isHeld(), 'the lock is released after the add');

        // The next add of the name, which waited for the lock, finds it and is refused without a write.
        $heldAt = [];
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:29 (`{name, value, type}`)
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/WordpressConfigView.vue:192 (a 422's field error is the alert text)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/config", ['name' => 'SITE_FLAG', 'value' => '2', 'type' => 'constant'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name' => sprintf(WordPressService::CONFIG_EXISTS_REFUSAL, 'SITE_FLAG')]);

        $this->assertSame([['list', true]], $heldAt);
        $this->assertFalse($isHeld(), 'a refused add releases the lock');
        $this->assertSame('1', $stored[0]['value']);
        $this->assertCount(1, $stored);
    }
}
