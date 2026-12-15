<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The `/wp/*` tool routes serve any project type and reach WP-CLI, whose refusal
 * of a project without WordPress names the home path. They answer "This project
 * is not a WordPress installation." as the `/wordpress/*` routes do, so an API
 * caller can tell it from a passing fault.
 */
class WpToolNotWordPressTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const NO_CORE = "Error: This does not seem to be a WordPress installation.\nThe used path is: /home/site1/public_html/\nPass --path=`path/to/wordpress` or run `wp core download`.";

    /**
     * @return array<string, array{string, string}>
     */
    public static function wpToolRoutes(): array
    {
        return [
            'options' => ['wp/options', 'engine.example.com/api/projects/site1/wp/options*'],
            'core updates' => ['wp/core/updates', 'engine.example.com/api/projects/site1/wp/core/updates*'],
        ];
    }

    #[DataProvider('wpToolRoutes')]
    public function test_a_project_without_wordpress_is_refused_as_not_wordpress(string $route, string $engineUrl): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            $engineUrl => Http::response(['message' => self::NO_CORE, 'errors' => ['engine' => [self::NO_CORE]]], 422),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:14 (new: an API caller reads the WP tool route of a project that has no WordPress)
            ->getJson("/api/projects/{$application->id}/{$route}")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:58 (the `message` of the refusal)
            ->assertJsonPath('message', 'This project is not a WordPress installation.');
    }
}
