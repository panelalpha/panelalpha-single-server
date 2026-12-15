<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `wp_users` holds a display name of 250 characters, an e-mail of 100 and a
 * login of 60 (WordPress schema.php); WordPress stores nothing longer, so a
 * longer value is refused on its field before the Engine.
 */
class WordPressUserColumnLimitsTest extends TestCase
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

    /**
     * @return array<string, array{string, string}>
     */
    public static function overLongUpdates(): array
    {
        return [
            'display name of 251' => ['display_name', str_repeat('H', 251)],
            'e-mail of 101' => ['email', 'admin@'.str_repeat('x', 60).'.'.str_repeat('y', 30).'.com'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('overLongUpdates')]
    public function test_an_update_over_the_column_width_is_refused_on_the_field(string $field, string $value): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:195 -> wp/users update
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users/1' => Http::response(['data' => []])]);

        $body = ['email' => 'admin@example.com', 'display_name' => 'Admin', 'role' => 'administrator'];
        $body[$field] = $value;

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/AppPasswordsModal.vue:230 (`Api.getErrorMessage(error)` on 422)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/users/1", $body)
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/wp/users/'));
    }

    public function test_an_update_at_the_column_width_reaches_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:195 -> wp/users update
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users/1' => Http::response(['data' => []])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/users/1", [
                'email' => 'admin@'.str_repeat('x', 60).'.'.str_repeat('y', 29).'.com',
                'display_name' => str_repeat('H', 250),
                'role' => 'administrator',
            ])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/wp/users/1'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function overLongCreates(): array
    {
        return [
            'login of 61' => ['username', str_repeat('u', 61)],
            'display name of 251' => ['display_name', str_repeat('H', 251)],
            'e-mail of 101' => ['email', 'admin@'.str_repeat('x', 60).'.'.str_repeat('y', 30).'.com'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('overLongCreates')]
    public function test_a_create_over_the_column_width_is_refused_on_the_field(string $field, string $value): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:140
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users*' => Http::response(['message' => 'Error: Unknown error creating new user.'], 422)]);

        $body = [
            'username' => 'editor2',
            'email' => 'editor2@example.com',
            'display_name' => 'Editor',
            'password' => 'Str0ng!Passw0rd#2026',
            'role' => 'editor',
        ];
        $body[$field] = $value;

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:27
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/users", $body)
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/AppPasswordsModal.vue:230 (`Api.getErrorMessage(error)` on 422)
            ->assertJsonValidationErrors($field);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/wp/users'));
    }
}
