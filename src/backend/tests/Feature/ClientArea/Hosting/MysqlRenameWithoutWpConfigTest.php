<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A WordPress project whose wp-config.php is missing (an install that never
 * finished, or the client deleted the file) has no site database: the Engine's
 * refused DB_NAME read counts as "no DB_NAME to follow", as the database user
 * delete does, so a rename of its databases still succeeds.
 */
class MysqlRenameWithoutWpConfigTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    public function test_a_database_of_a_wordpress_project_without_wp_config_is_renamed(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();
        $stderr = "Error: 'wp-config.php' not found.\nEither create one manually or use `wp config create`.";

        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67 -> index (WP-CLI fails without wp-config.php: 422)
            'engine.example.com/api/projects/site1/wp/config?*' => Http::response(['message' => $stderr, 'errors' => ['engine' => [$stderr]]], 422),
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:248-273 -> rename, 202 TaskResource with details from/to
            'engine.example.com/api/projects/site1/mysql/databases/site1_db1/rename' => Http::response(['data' => [
                'id' => 61, 'job_type' => 'RenameMysqlDatabase', 'status' => 'queued',
                'details' => ['action' => 'mysql_database_rename', 'from' => 'site1_db1', 'to' => 'site1_db1r'],
            ]], 202),
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
            'engine.example.com/api/tasks/61*' => Http::response(['data' => [
                'id' => 61, 'status' => 'completed', 'details' => ['action' => 'mysql_database_rename', 'from' => 'site1_db1', 'to' => 'site1_db1r'],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:53
            ->putJson("/api/server-accounts/{$application->id}/mysql/databases/site1_db1/name", ['name' => 'db1r'], ['Accept' => 'application/json'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/databases/databases.api.ts:53 (success alert + reload; body ignored)
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/mysql/databases/site1_db1/rename'));
        // There is no wp-config.php to point at the new name.
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/wp/config/'));
    }
}
