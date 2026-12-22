<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * WordPress cannot rename a login and the Engine has no field for it: an edit
 * that changes `username` is refused (422) instead of answering 200 and
 * keeping the old login. The Edit dialog sends the whole row, so the
 * unchanged login still saves.
 */
class WordPressUserLoginRenameTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function wordpressApplication(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:74 -> index
            'engine.example.com/api/projects/wpsite/wp/users?*' => Http::response(['data' => [
                ['ID' => 2, 'user_login' => 'hunt-editor', 'user_email' => 'editor@example.com', 'display_name' => 'Editor', 'roles' => ['editor']],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:195 -> wp/users update
            'engine.example.com/api/projects/wpsite/wp/users/2' => Http::response(['data' => []]),
        ]);

        return $application;
    }

    /**
     * The body the Edit dialog sends: the whole row with the edited values.
     *
     * @return array<string, mixed>
     */
    private function row(string $username): array
    {
        return ['id' => 2, 'username' => $username, 'email' => 'editor@example.com', 'password' => null, 'display_name' => 'Editor', 'role' => 'editor'];
    }

    public function test_a_changed_username_is_refused_and_nothing_is_updated(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
            ->putJson("/api/projects/{$application->id}/wordpress/users/2", $this->row('hunt-editor-renamed'))
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/WordpressUsersView.vue:268 (the refusal under the field it names)
            ->assertJsonPath('errors.username.0', 'The username of a WordPress user cannot be changed.');

        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PUT');
    }

    public function test_the_unchanged_username_still_saves(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
            ->putJson("/api/projects/{$application->id}/wordpress/users/2", $this->row('hunt-editor'))
            ->assertOk();

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/wp/users/2')
            && ! array_key_exists('login', $request->data())
            && ! array_key_exists('username', $request->data()));
    }
}
