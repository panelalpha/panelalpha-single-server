<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Engine runs a WordPress database import inside the request, without a task, so a database backup asked for
 * meanwhile waits behind it until the panel's timeout, answers "try again" and is made all the same. The panel
 * refuses that backup up front.
 */
final class BackupDuringDatabaseImportTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private User $user;

    private Application $site;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['sanctum.stateful' => []]);
        $this->user = User::factory()->create();
        $this->site = $this->syncedApplication($this->user, 'wpsite');
        $this->site->update(['type' => Application::TYPE_WORDPRESS]);
        Http::fake([
            // Engine: core/app/Http/Controllers/BackupContainerController.php:35 -> BackupContainerController::index
            'engine.example.com/api/backup-containers' => Http::response(['data' => [
                ['id' => 3, 'name' => 'local', 'driver' => 'local', 'location' => '/var/backups', 'has_credentials' => false, 'created_at' => '2026-10-01T00:00:00.000000Z', 'updated_at' => '2026-10-01T00:00:00.000000Z'],
            ]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:105 -> BackupController::store (202 + BackupResource)
            'engine.example.com/api/projects/wpsite/backups' => Http::response(['data' => [
                'id' => 5, 'kind' => 'manual', 'note' => null, 'contents' => ['files' => true, 'databases' => true],
                'async_status' => ['backup' => 'pending', 'source' => 'api', 'task_id' => 7], 'error' => null, 'size_bytes' => null,
                'created_at' => '2026-12-10T02:00:00.000000Z', 'items' => [],
            ]], 202),
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:56 -> index
            'engine.example.com/api/projects/wpsite/mysql/databases' => Http::response(['data' => [['database' => 'wpsite_wp', 'size_bytes' => 0]]]),
        ]);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function imports(): array
    {
        return [
            'the import route' => ['wp/database/import', ['file' => 'example.com/dump.sql']],
            'a raw WP-CLI import' => ['wp/command', ['args' => ['--skip-plugins', 'db', 'import', 'dump.sql']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('imports')]
    public function test_a_database_backup_is_refused_only_while_the_import_runs(string $path, array $body): void
    {
        $during = [];
        Http::fake(["engine.example.com/api/projects/wpsite/{$path}" => function () use (&$during) {
            $during = [$this->backup(true)[0], $this->backup(false)[0]];

            // Engine: core/app/Http/Controllers/User/Wp/WpDatabaseController.php:149 -> WpDatabaseController::import
            return Http::response(['data' => ['message' => 'Imported.'], 'exit_code' => 0, 'stdout' => '', 'stderr' => '']);
        }]);

        $this->import($path, $body)->assertOk();

        $this->assertSame([409, 200], $during, 'a backup of the files alone reads no table');
        $this->assertSame(200, $this->backup(true)[0]);
    }

    /** The import goes on after the panel stopped waiting for its answer. */
    public function test_an_import_the_panel_stopped_waiting_for_still_refuses_a_database_backup(): void
    {
        Http::fake(['engine.example.com/api/projects/wpsite/wp/database/import' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);

        $this->import('wp/database/import', ['file' => 'example.com/dump.sql'])->assertServerError();

        $this->assertSame([409, 'The project is busy with another operation. Please try again later.'], $this->backup(true));
        $this->travel(11)->minutes();
        $this->assertSame(200, $this->backup(true)[0]);
    }

    public function test_a_refused_import_refuses_no_backup(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpDatabaseController.php:149 -> WpDatabaseController::import
        Http::fake(['engine.example.com/api/projects/wpsite/wp/database/import' => Http::response(['message' => 'Error: the file could not be read'], 422)]);

        $this->import('wp/database/import', ['file' => 'example.com/none.sql'])->assertStatus(422);

        $this->assertSame(200, $this->backup(true)[0]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function import(string $path, array $body): \Illuminate\Testing\TestResponse
    {
        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:80 (Import SQL)
        return $this->actingAs($this->user)->postJson("/api/projects/{$this->site->id}/{$path}", $body);
    }

    /**
     * @return array{int, string|null} status and message
     */
    private function backup(bool $database): array
    {
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        $answer = $this->actingAs($this->user)
            ->postJson("/api/projects/{$this->site->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => $database]);

        return [$answer->getStatusCode(), $answer->json('message')];
    }
}
