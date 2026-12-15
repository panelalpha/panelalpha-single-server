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
 * The database dump tools (`wp_database_export`, `wp_database_import`, the same
 * call on REST and MCP): each known Engine refusal reads as its own sentence,
 * with no host path (the Engine's text names the project home, which the leak
 * check hides).
 */
final class WpDatabaseDumpRefusalTest extends TestCase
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

    /**
     * @param  array<string, mixed>  $problem
     * @return array<string, mixed>
     */
    private static function problem(array $problem): array
    {
        return ['message' => $problem['message'], 'errors' => ['file' => [$problem['message']]], 'problems' => [$problem]];
    }

    public function test_an_export_to_a_bare_file_name_says_to_use_a_folder_below_the_home(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpDatabaseController.php:80 -> WpDatabaseController::export
        // Engine: core/app/System/Project/PhpHosting/WordPress/WpCli.php:234 -> WpCli::writableProjectFile (`file_in_home_root`)
        Http::fake(['engine.example.com/api/projects/site1/wp/database/export' => Http::response(self::problem([
            'field' => 'file',
            'code' => 'file_in_home_root',
            'message' => 'The top of the project home /home/site1 belongs to root, so /home/site1/dump.sql cannot be written; choose a file in a folder below it, such as a domain folder.',
        ]), 422)]);

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:65 (a REST client given `<panel>/api` names its own file; the CA writes into the domain folder itself)
        // CA reads: src/frontend/client-area/src/entities/wordpress/wp-database-transfer.ts:220 (the failed export shows the refusal's `message`)
        $response = $this->actingAs($this->owner)->postJson('/api/projects/1/wp/database/export', ['file' => 'dump.sql'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The top of the project home cannot hold files. Choose a file in a folder below it, such as the domain folder: example.com/backup.sql.');

        $this->assertStringNotContainsString('/home/', (string) $response->getContent());
    }

    public function test_an_import_outside_the_project_and_of_a_missing_file_name_the_problem(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpDatabaseController.php:149 -> WpDatabaseController::import
        // Engine: core/app/System/Project/PhpHosting/WordPress/WpCli.php:421 -> WpCli::homeFile (`file_outside_project`)
        // Engine: core/app/Http/Controllers/User/Wp/WordPressController.php:37 -> WordPressController::respond (WP-CLI's error as `{message}`)
        Http::fake(['engine.example.com/api/projects/site1/wp/database/import' => Http::sequence()
            ->push(self::problem([
                'field' => 'file',
                'code' => 'file_outside_project',
                'message' => 'The file must be inside the project home /home/site1, absolute or relative to it; ../../../../etc/passwd is not.',
            ]), 422)
            ->push(['message' => 'Error: Import file missing or not readable: /home/site1/example.com/nope.sql'], 422),
        ]);

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:80 (a REST client given `<panel>/api` names a path that climbs out)
        // CA reads: src/frontend/client-area/src/entities/wordpress/wp-database-transfer.ts:220 (the failed import shows the refusal's `message`)
        $outside = $this->actingAs($this->owner)->postJson('/api/projects/1/wp/database/import', ['file' => '../../../../etc/passwd'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The file must be inside the project. Give a path relative to the project home, such as example.com/backup.sql, or on a project that runs in its own containers one relative to the WordPress directory.');
        $this->assertStringNotContainsString('/home/', (string) $outside->getContent());

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:80 (a REST client given `<panel>/api` imports a file that is not there)
        // CA reads: src/frontend/client-area/src/entities/wordpress/wp-database-transfer.ts:220 (the failed import shows the refusal's `message`)
        $missing = $this->actingAs($this->owner)->postJson('/api/projects/1/wp/database/import', ['file' => 'example.com/nope.sql'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The SQL file was not found in the project or cannot be read. Upload it first, then give its path relative to the project home, such as example.com/backup.sql.');
        $this->assertStringNotContainsString('/home/', (string) $missing->getContent());
    }
}
