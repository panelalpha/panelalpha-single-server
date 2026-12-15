<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * WordPress drops the tags of a display name, so one that is only a tag
 * (`<script>alert(1)</script>`) is refused on the field, as an empty one is;
 * a name with text besides its tags still reaches the Engine.
 */
class WordPressUserDisplayNameTagsTest extends TestCase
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

    public function test_a_create_with_a_tag_only_display_name_is_refused_on_the_field(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:140
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users*' => Http::response(['data' => ['id' => 7]])]);

        foreach (['<script>alert(1)</script>', ' <b> </b> '] as $displayName) {
            // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:27
            $this->actingAs($user)
                ->postJson("/api/projects/{$application->id}/wordpress/users", [
                    'username' => 'editor2',
                    'email' => 'editor2@example.com',
                    'display_name' => $displayName,
                    'password' => 'Str0ng!Passw0rd#2026',
                    'role' => 'editor',
                ])
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/AppPasswordsModal.vue:230 (`Api.getErrorMessage(error)` on 422)
                ->assertJsonValidationErrors('display_name');
        }

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/wp/users'));
    }

    public function test_an_update_with_a_tag_only_display_name_is_refused_and_text_with_tags_is_sent(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:195 -> wp/users update
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users/1' => Http::response(['data' => []])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/users/1", ['email' => 'admin@example.com', 'display_name' => '<script>alert(1)</script>', 'role' => 'administrator'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/AppPasswordsModal.vue:230 (`Api.getErrorMessage(error)` on 422)
            ->assertJsonValidationErrors('display_name');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/wp/users/'));

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/users/1", ['email' => 'admin@example.com', 'display_name' => '<b>Bold</b> Name', 'role' => 'administrator'])
            ->assertOk();
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/wp/users/1'));
    }
}
