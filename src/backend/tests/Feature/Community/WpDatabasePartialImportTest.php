<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * An SQL import MySQL applied only in part: the Engine says so (how many
 * statements were rejected, that the database may hold part of the file, and
 * mysql's own error lines), but its text names the file's home path. The
 * count, the warning and each error line reach the client; the paths do not.
 */
final class WpDatabasePartialImportTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
    }

    public function test_a_partly_applied_import_says_so_with_mysqls_reason_and_no_host_path(): void
    {
        $message = "MySQL rejected 1 statement(s) in /home/site1/example.com/partial.sql, so it was not fully imported and the database may hold part of it:\n"
            ."ERROR 1227 (42000) at line 3 in file: '/home/site1/example.com/partial.sql': Access denied; you need (at least one of) the SET USER privilege(s) for this operation";
        // Engine: core/app/Http/Controllers/User/Wp/WpDatabaseController.php:149 -> WpDatabaseController::import
        // Engine: core/app/System/Project/PhpHosting/WordPress/Database.php:106 -> Database::refuseRejectedStatements (a 422 with the text)
        Http::fake(['engine.example.com/api/projects/site1/wp/database/import' => Http::response(['message' => $message], 422)]);

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:80 (Import SQL)
        $response = $this->actingAs($this->owner)->postJson('/api/projects/1/wp/database/import', ['file' => 'example.com/partial.sql'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/wordpress/wp-database-transfer.ts:220 (the failed import shows the refusal's `message`)
            ->assertJsonPath('message', "MySQL rejected 1 statement(s) in the SQL file, so it was not fully imported and the database may hold part of it.\n"
                .'ERROR 1227 (42000) at line 3: Access denied; you need (at least one of) the SET USER privilege(s) for this operation');

        $this->assertStringNotContainsString('/home/', (string) $response->getContent());
    }
}
