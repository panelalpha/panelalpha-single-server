<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The CA sends a plugin or theme search term as one encoded path segment, so
 * a term with a `/` (`SEO/SEM`) arrives as `%2F`. Routing matches the decoded
 * path, so the term parameter must take the rest of the path or the search is
 * a route-not-found 404 and the page shows no results.
 */
class WordPressSearchTermSlashTest extends TestCase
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
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    public function test_a_search_term_with_a_slash_reaches_the_engine_whole(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:136 -> Plugins::search
        Http::fake([
            'engine.example.com/api/projects/wpsite/wp/plugins/search*' => Http::response(['data' => [
                ['name' => 'SEO Tools', 'slug' => 'seo-tools'],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:136 -> Themes::search
            'engine.example.com/api/projects/wpsite/wp/themes/search*' => Http::response(['data' => [
                ['name' => 'Neve', 'slug' => 'neve'],
            ]]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:65 (`encodeURIComponent(term)`)
            ->getJson("/api/projects/{$application->id}/wordpress/plugins/new/search/SEO%2FSEM")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:66
            ->assertJsonPath('data.0.slug', 'seo-tools');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:65 (`encodeURIComponent(term)`)
            ->getJson("/api/projects/{$application->id}/wordpress/themes/new/search/one%2Fpage")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-themes.api.ts:66
            ->assertJsonPath('data.0.slug', 'neve');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/wp/plugins/search')
            && ($request->data()['term'] ?? null) === 'SEO/SEM');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/wp/themes/search')
            && ($request->data()['term'] ?? null) === 'one/page');
    }
}
