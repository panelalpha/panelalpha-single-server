<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Databases page's "none" preset revokes every privilege of a user on a
 * database. On the user and database the WordPress site connects with, that
 * takes the site down while the project still reads active, so the panel
 * refuses it, as it refuses deleting either of them.
 */
class MysqlSitePrivilegesTest extends TestCase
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
     * @param  bool  $readable  false for the Engine's 422 of a wp-config.php it cannot read
     */
    private function fakeEngine(bool $readable = true): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67 (the wp/config list in `data`)
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/site1/wp/config?*' => $readable
                ? Http::response(['data' => [
                    ['name' => 'DB_NAME', 'value' => 'site1_wp', 'type' => 'constant'],
                    ['name' => 'DB_USER', 'value' => 'site1_wpu', 'type' => 'constant'],
                ]])
                : Http::response(['message' => 'WP-CLI command failed.'], 422),
            // Engine: core/app/Http/Controllers/User/Mysql/PrivilegesController.php:137
            'engine.example.com/api/projects/site1/mysql/privileges/*' => Http::response(['data' => []]),
        ]);
    }

    private static function refusal(): string
    {
        return str_replace([':user', ':database'], ['site1_wpu', 'site1_wp'], ServerAccountService::SITE_DATABASE_PRIVILEGES_REFUSAL);
    }

    public function test_revoking_the_site_users_privileges_on_the_site_database_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:114
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/privileges/site1_wpu/site1_wp")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/databases/DatabasesView.vue:950
            ->assertJsonPath('errors.0.0', self::refusal());

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_revoking_them_by_the_unprefixed_names_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:114
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/privileges/wpu/wp")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/databases/DatabasesView.vue:950
            ->assertJsonPath('errors.0.0', self::refusal());

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_a_grant_below_what_wordpress_needs_is_refused_on_the_site_database(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:114
            ->putJson("/api/server-accounts/{$application->id}/mysql/privileges/site1_wpu/site1_wp", ['privileges' => 'SELECT'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/databases/DatabasesView.vue:950
            ->assertJsonPath('errors.0.0', self::refusal());

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    public function test_a_grant_that_keeps_what_wordpress_needs_is_stored(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine();

        foreach (['SELECT,INSERT,UPDATE,DELETE,CREATE,ALTER', 'ALL PRIVILEGES'] as $privileges) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:114
                ->putJson("/api/server-accounts/{$application->id}/mysql/privileges/site1_wpu/site1_wp", ['privileges' => $privileges])
                ->assertOk();
        }

        $this->assertCount(2, Http::recorded(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/mysql/privileges/site1_wpu/site1_wp')));
    }

    public function test_the_site_users_privileges_on_another_database_can_be_revoked(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:114
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/privileges/site1_wpu/site1_other")
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/mysql/privileges/site1_wpu/site1_other'));
    }

    public function test_another_users_privileges_on_the_site_database_can_be_revoked(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:114
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/privileges/site1_reader/site1_wp")
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/mysql/privileges/site1_reader/site1_wp'));
    }

    public function test_a_site_whose_wp_config_cannot_be_read_does_not_hold_its_privileges_back(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);
        $this->fakeEngine(readable: false);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:114
            ->deleteJson("/api/server-accounts/{$application->id}/mysql/privileges/site1_wpu/site1_wp")
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/mysql/privileges/site1_wpu/site1_wp'));
    }
}
