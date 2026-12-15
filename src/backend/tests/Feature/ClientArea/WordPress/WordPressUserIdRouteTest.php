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
 * A WordPress user id in the path is a positive integer: WP-CLI would cast `3.9`
 * to user 3, and the Engine's router refuses ` 6` and `-5` with a 502. Anything else is the route's 404 and never reaches the Engine;
 * the delete also takes the e-mail address the CA deletes by.
 */
class WordPressUserIdRouteTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function malformedIds(): array
    {
        $ids = ['a decimal' => '3.9', 'a negative' => '-5', 'a leading space' => '%206', 'zero' => '0', 'a word' => 'abc'];
        $cases = [];
        foreach ($ids as $name => $id) {
            $cases["update, {$name}"] = ['PUT', "wordpress/users/{$id}"];
            $cases["reset-password, {$name}"] = ['PUT', "wordpress/users/{$id}/reset-password"];
            if ($id !== 'abc') {
                $cases["delete, {$name}"] = ['DELETE', "wordpress/users/{$id}"];
            }
        }

        return $cases;
    }

    #[DataProvider('malformedIds')]
    public function test_a_malformed_user_id_is_a_404_without_an_engine_call(string $method, string $path): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
        $this->actingAs($user)
            ->json($method, "/api/projects/{$application->id}/{$path}", ['email' => 'x@example.com', 'role' => 'subscriber'])
            ->assertNotFound();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/wp/'));
    }

    public function test_a_positive_id_and_an_email_still_reach_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // WordPress endpoints require a detected WordPress project.
        $application->update(['type' => Application::TYPE_WORDPRESS]);
        // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:257 -> WpUserController::destroy
        Http::fake(['engine.example.com/api/projects/site1/wp/users/*' => Http::response(['data' => ['success' => true]])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:56
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/wordpress/users/12")->assertOk();
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:56
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/wordpress/users/a%2Bb%40example.com")->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/wp/users/12'));
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_contains(urldecode($request->url()), '/wp/users/a+b@example.com'));
    }
}
