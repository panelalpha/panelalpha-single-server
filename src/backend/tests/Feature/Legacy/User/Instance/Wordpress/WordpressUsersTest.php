<?php

namespace Tests\Feature\Legacy\User\Instance\Wordpress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's WordPress user tests. The CA calls `/api/instances/...`,
 * which axios rewrites to `/api/projects/...` in single-server mode.
 */
class WordpressUsersTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function wordpressApplication(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        // WordPress endpoints require a detected WordPress project.
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    public function test_list_wordpress_users(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:75
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users*' => Http::response(['data' => [
            ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.com', 'display_name' => 'Admin', 'roles' => ['administrator'], 'user_registered' => '2026-01-01 00:00:00'],
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:105
        // CA reads: src/frontend/client-area/src/entities/project/wp-admin-sso.ts:22
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/users")
            ->assertStatus(200)
            ->assertJsonPath('data.0.username', 'admin');
    }

    public function test_list_wordpress_users_with_role_filter(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:75
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users*' => Http::response(['data' => [
            ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.com', 'display_name' => 'Admin', 'roles' => ['administrator'], 'user_registered' => '2026-01-01 00:00:00'],
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:105
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/WordpressUsersTable.vue:68
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/users?role=administrator")
            ->assertStatus(200)
            ->assertJsonPath('data.0.role', ['administrator']);

        // The CA's `role` reaches the Engine as `role`.
        Http::assertSent(fn ($request) => ($request['role'] ?? null) === 'administrator');
    }

    public function test_create_wordpress_user(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:140
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users' => Http::response(['data' => ['user' => 'editor']])]);

        // A fixed password: a faker one does not satisfy the create request's `Password::defaults()` rule.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:27
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:27
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/users", [
                'username' => 'editor',
                'email' => 'editor@example.com',
                'display_name' => 'Editor',
                'password' => 'Secret-Password1!',
                'role' => 'editor',
            ])
            ->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_create_wordpress_user_with_send_email(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:140
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users' => Http::response(['data' => ['user' => 'author']])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:27
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:27
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/users", [
                'username' => 'author',
                'email' => 'author@example.com',
                'display_name' => 'Author',
                'password' => 'Secret-Password1!',
                'role' => 'author',
                'send_email' => true,
            ])
            ->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_update_wordpress_user(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:195
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users/1' => Http::response(['data' => []])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/users/1", [
                'email' => 'editor@example.com',
                'display_name' => 'Editor',
                'role' => 'contributor',
            ])
            ->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_update_wordpress_user_with_password(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:195
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users/1' => Http::response(['data' => []])]);

        // The update keeps the 1.x `nullable|string|max:255` password rule, so a weak password is accepted.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/users/1", [
                'email' => 'editor@example.com',
                'display_name' => 'Editor',
                'password' => 'weakpass',
                'role' => 'subscriber',
            ])
            ->assertStatus(200)
            ->assertJson(['success' => true]);
    }

    public function test_delete_wordpress_user(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:257
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users/test%40example.com' => Http::response(['data' => ['user' => 'test@example.com', 'message' => "Success: Deleted user 'test'."]])]);

        // The CA deletes by e-mail, which the Engine accepts as `{user}`.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:56
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:56
        $this->actingAs($user)
            ->deleteJson("/api/projects/{$application->id}/wordpress/users/test@example.com")
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/wp/users/test%40example.com'));
    }
}
