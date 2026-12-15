<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `GET /projects/{id}/wp/options/{option}` (`wp_option_get`) for an option the
 * site never stored: the Project Details page reads `WPLANG` on every load, and
 * a site that never changed its language has no such option. A missing option
 * is `value: null`; any other WP-CLI failure stays the Engine's 422.
 */
class WpOptionMissingTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function application(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    private static function failure(string $message): \GuzzleHttp\Promise\PromiseInterface
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
        return Http::response(['message' => $message, 'errors' => ['engine' => [$message]]], 422);
    }

    public function test_an_option_the_site_never_stored_reads_as_null(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            'engine.example.com/api/projects/wpsite/wp/options/WPLANG*' => self::failure("Error: Could not get 'WPLANG' option. Does it exist?"),
        ]);

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:14 (new: wp-tools.api.ts getSiteLanguage)
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/SiteLanguageSelect.vue:41 (the site language, English when empty)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wp/options/WPLANG")
            ->assertOk()
            ->assertExactJson(['data' => ['value' => null]]);
    }

    public function test_another_wp_cli_failure_stays_a_422(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            'engine.example.com/api/projects/wpsite/wp/options/WPLANG*' => self::failure('Error: Error establishing a database connection.'),
        ]);

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:14 (new: wp-tools.api.ts getSiteLanguage)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wp/options/WPLANG")
            ->assertStatus(422);
    }
}
