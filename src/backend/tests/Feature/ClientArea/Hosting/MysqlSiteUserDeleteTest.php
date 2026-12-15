<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Engine refuses to delete the database a WordPress site runs on but not the
 * MySQL user it connects as (`DB_USER`), so the panel refuses that delete.
 */
class MysqlSiteUserDeleteTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function wordPressSite(User $user): Application
    {
        $application = $this->syncedApplication($user, 'site1', ['details' => ['mysql_prefix' => 'site1_']]);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();

        return $application;
    }

    /**
     * @param  array<string, mixed>|null  $config  the `wp/config` list, or null for the Engine's 422 of a broken file
     */
    private function fakeEngine(?array $config): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67 (the `wp/config` list in `data`)
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/site1/wp/config?*' => $config === null
                ? Http::response(['message' => 'WP-CLI command failed.'], 422)
                : Http::response(['data' => $config]),
            // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:150 -> destroy()
            'engine.example.com/api/projects/site1/mysql/users/*' => Http::response(['data' => []]),
        ]);
    }

    public function test_the_user_the_wordpress_site_connects_as_is_not_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine([
            ['name' => 'DB_NAME', 'value' => 'site1_wp', 'type' => 'constant'],
            ['name' => 'DB_USER', 'value' => 'site1_wp', 'type' => 'constant'],
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/users/site1_wp")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/databases/DatabasesView.vue:954
            ->assertJsonPath('errors.0.0', "The MySQL user 'site1_wp' is the one the project's WordPress connects as (DB_USER in wp-config.php) and cannot be deleted while the site uses it.");

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    /** The CA body carries the unprefixed name; the Engine adds the account prefix. */
    public function test_the_site_user_sent_without_its_prefix_is_not_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine([
            ['name' => 'DB_USER', 'value' => 'site1_wp', 'type' => 'constant'],
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/users/wp")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/databases/DatabasesView.vue:954
            ->assertJsonPath('errors.0.0', "The MySQL user 'site1_wp' is the one the project's WordPress connects as (DB_USER in wp-config.php) and cannot be deleted while the site uses it.");

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_another_user_sent_without_its_prefix_is_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine([
            ['name' => 'DB_USER', 'value' => 'site1_wp', 'type' => 'constant'],
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/users/app")
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/mysql/users/app'));
    }

    public function test_another_user_of_the_wordpress_site_is_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine([
            ['name' => 'DB_USER', 'value' => 'site1_wp', 'type' => 'constant'],
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/users/site1_app")
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/mysql/users/site1_app'));
    }

    public function test_a_site_whose_wp_config_cannot_be_read_does_not_hold_its_users_back(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine(null);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/users/site1_wp")
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/mysql/users/site1_wp'));
    }
}
