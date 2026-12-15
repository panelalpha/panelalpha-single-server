<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Http\Controllers\Project\WordPressController;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `POST /projects/{id}/sso-url` for a WordPress user id the site does not
 * have: the Engine's 422 carries WP-CLI's output, which starts
 * with PHP deprecation notices and the wp-cli phar path. The client gets a
 * plain "no such user" instead; another SSO failure keeps its message.
 */
class WordPressSsoUnknownUserTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string WP_CLI_NOISE = "Deprecated: Mustache_Engine::loadSource(): Implicitly marking parameter \$cache as nullable is deprecated in phar:///opt/wp-cli.phar/vendor/mustache/mustache/src/Mustache/Engine.php on line 712\nError: Invalid user ID, email or login: '99999'";

    private function application(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    private function fakeEngine(string $ssoUser, string $message): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WordPressController.php:38
            "engine.example.com/api/projects/wpsite/wp/users/{$ssoUser}/sso" => Http::response(['message' => $message], 422),
            // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:75
            'engine.example.com/api/projects/wpsite/wp/users?*' => Http::response(['data' => [
                ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.com', 'roles' => 'administrator'],
            ]]),
        ]);
    }

    public function test_an_unknown_wordpress_user_gets_a_plain_refusal(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine('99999', self::WP_CLI_NOISE);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:113 (`{user}`)
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingInstallationInProgressModal.vue:579 (field errors shown via `Api.getErrorMessage`)
        $response = $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/sso-url", ['user' => 99999])
            ->assertStatus(422)
            ->assertJsonPath('errors.user.0', WordPressController::WORDPRESS_USER_NOT_FOUND);

        $this->assertStringNotContainsString('phar://', (string) $response->getContent());
        $this->assertStringNotContainsString('Deprecated', (string) $response->getContent());
    }

    public function test_another_sso_failure_for_a_listed_user_is_not_called_a_missing_user(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine('1', 'The site could not be loaded.');

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:113 (`{user}`)
        $response = $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/sso-url", ['user' => 1])
            ->assertStatus(422);

        $this->assertStringNotContainsString(WordPressController::WORDPRESS_USER_NOT_FOUND, (string) $response->getContent());
    }
}
