<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The site name is WordPress's `blogname`, which the RSS feed prints as XML: a control character (NUL, a line break)
 * is refused like markup, and never reaches the project or WordPress.
 */
class SiteNameControlCharactersTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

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

    /**
     * @return array<string, array{string}>
     */
    public static function names(): array
    {
        return [
            'a NUL' => ["shop\u{0000}feed"],
            'a line break inside' => ["My\nShop"],
            'an escape' => ["My\u{001B}Shop"],
            'a DEL' => ["My\u{007F}Shop"],
        ];
    }

    #[DataProvider('names')]
    public function test_a_site_name_with_a_control_character_is_refused(string $name): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $before = $application->name;
        Http::fake();

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/site-name", ['name' => $name])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:255 (the alert shows the field's message)
            ->assertJsonValidationErrors(['name' => 'The site name cannot contain control characters such as a line break.']);

        $this->assertSame($before, $application->fresh()->name);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/wp/options/blogname'));
    }
}
