<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\WordPressService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The wp-config editor writes DB_NAME and DB_USER as they come. One that names
 * no database or user of the account makes WordPress unable to connect, so the
 * site answers 500: the editor refuses it, as it refuses a table prefix no
 * table uses.
 */
class WordPressDatabaseLoginConfigTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function wordPressSite(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite', ['details' => ['mysql_prefix' => 'wpsite_']]);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();

        // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67 (the wp/config list in `data`)
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config?*' => Http::response(['data' => [
                ['name' => 'DB_NAME', 'value' => 'wpsite_wp', 'type' => 'constant'],
                ['name' => 'DB_USER', 'value' => 'wpsite_wpu', 'type' => 'constant'],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/wpsite/wp/config/*' => Http::response(['data' => ['constant' => 'DB_NAME', 'value' => 'wpsite_wp']]),
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:58 -> index()
            'engine.example.com/api/projects/wpsite/mysql/databases' => Http::response(['data' => [
                ['database' => 'wpsite_wp', 'size_bytes' => 2048],
                ['database' => 'wpsite_copy', 'size_bytes' => 2048],
            ]]),
            // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:52 -> index()
            'engine.example.com/api/projects/wpsite/mysql/users' => Http::response(['data' => [
                ['user' => 'wpsite_wpu', 'databases' => ['wpsite_wp']],
                ['user' => 'wpsite_copyu', 'databases' => ['wpsite_copy']],
            ]]),
        ]);

        return $application;
    }

    public function test_a_db_name_that_names_no_database_of_the_account_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:41
            ->putJson("/api/projects/{$application->id}/wordpress/config/DB_NAME", ['value' => 'wpsite_no_such_db', 'type' => 'constant'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/WordpressConfigView.vue:248
            ->assertJsonValidationErrors(['value' => sprintf(WordPressService::CONFIG_DATABASE_REFUSAL, 'wpsite_no_such_db')]);

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    public function test_a_db_user_that_names_no_user_of_the_account_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:41
            ->putJson("/api/projects/{$application->id}/wordpress/config/DB_USER", ['value' => 'otheraccount_wpu', 'type' => 'constant'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/WordpressConfigView.vue:248
            ->assertJsonValidationErrors(['value' => sprintf(WordPressService::CONFIG_DATABASE_USER_REFUSAL, 'otheraccount_wpu')]);

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    public function test_a_database_and_user_of_the_account_are_written(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:41
            ->putJson("/api/projects/{$application->id}/wordpress/config/DB_NAME", ['value' => 'wpsite_copy', 'type' => 'constant'])
            ->assertOk();
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:41
            ->putJson("/api/projects/{$application->id}/wordpress/config/DB_USER", ['value' => 'wpsite_copyu', 'type' => 'constant'])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/wp/config/DB_NAME') && $request['value'] === 'wpsite_copy');
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/wp/config/DB_USER') && $request['value'] === 'wpsite_copyu');
    }

    public function test_the_unchanged_value_is_written_without_a_listing(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:41
            ->putJson("/api/projects/{$application->id}/wordpress/config/DB_NAME", ['value' => 'wpsite_wp', 'type' => 'constant'])
            ->assertOk();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/mysql/'));
    }
}
