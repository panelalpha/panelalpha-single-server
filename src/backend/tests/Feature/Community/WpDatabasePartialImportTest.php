<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;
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

    public function test_a_folder_given_as_the_file_says_what_to_give_instead(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpDatabaseController.php:149 -> WpDatabaseController::import (mysql's own error line)
        Http::fake(['engine.example.com/api/projects/site1/wp/database/import' => Http::response(['message' => "ERROR at line 1: Can't read from a directory '/home/site1/example.com'"], 422)]);

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:80 (Import SQL)
        $this->actingAs($this->owner)->postJson('/api/projects/1/wp/database/import', ['file' => 'example.com'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/wordpress/wp-database-transfer.ts:220 (the failed import shows the refusal's `message`)
            ->assertJsonPath('message', EngineText::IMPORT_FILE_MISSING);
    }

    /**
     * The Engine's pre-check of a file that is not a SQL dump says what
     * to do; the client gets that, without the file's home path.
     *
     * @return array<string, array{string}>
     */
    public static function notSqlDumps(): array
    {
        return [
            'gzip' => ['is gzip-compressed: unpack it (gunzip) and import the .sql file inside'],
            'archive' => ['is a compressed archive (zip, bzip2 or xz): unpack it and import the .sql file inside'],
            'utf-16' => ['is UTF-16 text: save it as UTF-8 and import it again'],
            'binary' => ['holds binary data, not SQL text: export the database as a .sql dump and import that'],
            'not sql' => ['does not start with a SQL statement (such as SET, CREATE, DROP or INSERT), so it is not a SQL dump'],
            'unreadable' => ['could not be read'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notSqlDumps')]
    public function test_a_file_that_is_not_a_sql_dump_says_what_to_do_without_the_host_path(string $what): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpDatabaseController.php:149 -> WpDatabaseController::import
        // Engine: core/app/System/Project/PhpHosting/WordPress/Database.php:135 -> Database::refuseNonSqlCode (a 422 with the text)
        Http::fake(['engine.example.com/api/projects/site1/wp/database/import' => Http::response(
            ['message' => "Error: /home/site1/example.com/dump.sql {$what}, so it was not imported and the database is unchanged."],
            422,
        )]);

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:80 (Import SQL)
        $response = $this->actingAs($this->owner)->postJson('/api/projects/1/wp/database/import', ['file' => 'example.com/dump.sql'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/wordpress/wp-database-transfer.ts:220 (the failed import shows the refusal's `message`)
            ->assertJsonPath('message', "The SQL file {$what}, so it was not imported and the database is unchanged.");

        $this->assertStringNotContainsString('/home/', (string) $response->getContent());
    }
}
