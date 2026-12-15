<?php

namespace Tests\AiConsole\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\AiConsole\Support\ConsoleSwitch;
use Tests\TestCase;

/**
 * `ai-console.available` (`AI_CONSOLE_AVAILABLE`, off by default): while the
 * release does not offer the console, nothing turns it on, neither the env nor
 * the panel's stored switch. `/home` says off, every route answers 404 and the
 * skills are not synced. Offered again, the stored switch applies as before.
 */
final class ConsoleAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_unavailable_wins_over_the_env_and_the_stored_switch(): void
    {
        $user = User::factory()->create();
        Setting::set(ConsoleSwitch::SETTING, 'true');
        config(['ai-console.available' => false, 'ai-console.enabled' => true]);

        $this->assertFalse(ConsoleSwitch::available());
        $this->assertFalse(app(ConsoleSwitch::class)->enabled());
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:21 (new: the AI Console tab's flag)
        $this->actingAs($user)->getJson('/api/home')->assertOk()->assertJsonPath('app.ai_console', false);

        config(['ai-console.available' => true]);

        $this->assertTrue(app(ConsoleSwitch::class)->enabled());
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:21 (new: the AI Console tab's flag)
        $this->actingAs($user)->getJson('/api/home')->assertOk()->assertJsonPath('app.ai_console', true);
    }

    public function test_every_route_answers_404_while_unavailable(): void
    {
        $user = User::factory()->create();
        Setting::set(ConsoleSwitch::SETTING, 'true');
        config(['ai-console.available' => false]);

        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(static fn ($route): bool => str_starts_with((string) $route->getName(), 'ai-console.'));
        $this->assertGreaterThan(10, $routes->count());

        foreach ($routes as $route) {
            $method = $route->methods()[0];
            $uri = '/'.preg_replace(
                ['/\{conversation\}/', '/\{message\}/', '/\{call\}/', '/\{name\}/'],
                ['0b6f5f0e-6a43-4a43-9f3c-2b1d8a6b9c11', '1c7f5f0e-6a43-4a43-9f3c-2b1d8a6b9c12', 'call-1', 'image.png'],
                $route->uri(),
            );

            // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:223 (new: the AI Console's requests)
            $this->actingAs($user)->json($method, $uri, ['message' => 'List my projects'])->assertNotFound();
        }
    }

    public function test_the_skills_are_not_synced_while_unavailable(): void
    {
        $sync = collect(app(Schedule::class)->events())
            ->first(static fn (Event $event): bool => $event->description === 'ai-console-skills-sync');
        $this->assertNotNull($sync);

        config(['ai-console.available' => false]);
        $this->assertFalse($sync->filtersPass($this->app));

        config(['ai-console.available' => true]);
        $this->assertTrue($sync->filtersPass($this->app));
    }
}
