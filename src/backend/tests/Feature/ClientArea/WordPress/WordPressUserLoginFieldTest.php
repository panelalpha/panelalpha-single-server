<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Engine keys a refused username `login`; the panel answers it on the
 * request's `username` field.
 */
class WordPressUserLoginFieldTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function wordpressApplication(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        // WordPress endpoints require a detected WordPress project.
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    public function test_the_engines_login_error_is_answered_on_username(): void
    {
        $user = User::factory()->create();
        $application = $this->wordpressApplication($user);

        // Engine: core/app/Http/Requests/Wp/WpUserCreateRequest.php:21 (`login` with the WpCliArgument::LOGIN rule)
        Http::fake(['engine.example.com/api/projects/wpsite/wp/users' => Http::response([
            'message' => 'The login format is invalid.',
            'errors' => ['login' => ['The login format is invalid.']],
        ], 422)]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:27
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/AppPasswordsModal.vue:230
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/wordpress/users", [
                'username' => '<script>alert(1)</script>',
                'email' => 'editor@example.com',
                'display_name' => 'Editor',
                'password' => 'Secret-Password1!',
                'role' => 'editor',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['username' => 'The username format is invalid.'])
            ->assertJsonMissingValidationErrors('login');
    }
}
