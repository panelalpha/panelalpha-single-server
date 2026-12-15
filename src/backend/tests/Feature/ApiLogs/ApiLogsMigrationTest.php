<?php

namespace Tests\Feature\ApiLogs;

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ApiLogs\ApiLogsServiceProvider;
use ReflectionClass;
use Tests\TestCase;

/**
 * `panelalpha/api-logs`' own migration (`2026_11_25_200000`), loaded by its
 * provider: up lets a row have an admin and no user, down takes the admins'
 * rows out (the old `user_id` holds none) and both keep the users' foreign
 * key, so a down/up round trip leaves the table as `migrate` made it.
 */
class ApiLogsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const string NAME = '2026_11_25_200000_add_admins_to_api_activity_logs_table';

    public function test_the_package_registers_and_has_run_its_migration(): void
    {
        $this->assertContains(realpath(self::directory()), array_map('realpath', app('migrator')->paths()));
        $this->assertTrue(DB::table('migrations')->where('migration', self::NAME)->exists());
        $this->assertSame(['admin_id', 'created_at'], $this->adminIndex());
    }

    public function test_down_takes_the_admins_rows_and_column_out_and_up_puts_the_column_back(): void
    {
        $user = User::factory()->create();
        $this->entry(['user_id' => $user->id, 'token_name' => 'user row']);
        $this->entry(['admin_id' => 7, 'token_type' => ApiActivityLog::TOKEN_ADMIN, 'token_name' => 'admin row']);
        $migration = $this->migration();

        $migration->down();

        $this->assertFalse(Schema::hasColumn('api_activity_logs', 'admin_id'));
        $this->assertNull($this->adminIndex());
        $this->assertFalse($this->nullable('user_id'));
        $this->assertSame(['user row'], DB::table('api_activity_logs')->pluck('token_name')->all());
        $this->assertSame([['user_id'], 'users', ['id']], $this->userForeignKey());

        $migration->up();

        $this->assertTrue(Schema::hasColumn('api_activity_logs', 'admin_id'));
        $this->assertTrue($this->nullable('user_id'));
        $this->assertTrue($this->nullable('admin_id'));
        $this->assertSame(['admin_id', 'created_at'], $this->adminIndex());
        $this->assertSame([['user_id'], 'users', ['id']], $this->userForeignKey());
        $this->entry(['admin_id' => 8, 'token_type' => ApiActivityLog::TOKEN_ADMIN, 'token_name' => 'admin again']);
        $this->assertSame(['user row', 'admin again'], ApiActivityLog::query()->orderBy('id')->pluck('token_name')->all());

        // The foreign key still takes a user's rows with the user.
        $user->delete();
        $this->assertSame(['admin again'], ApiActivityLog::query()->pluck('token_name')->all());
    }

    public function test_down_on_an_empty_table_and_up_again_is_clean(): void
    {
        $migration = $this->migration();

        $migration->down();
        $migration->up();
        $migration->down();
        $migration->up();

        $this->assertSame(['admin_id', 'created_at'], $this->adminIndex());
        $this->assertSame(0, ApiActivityLog::query()->count());
    }

    private static function directory(): string
    {
        $provider = (new ReflectionClass(ApiLogsServiceProvider::class))->getFileName();
        self::assertIsString($provider);

        return dirname($provider, 2).'/database/migrations';
    }

    private function migration(): Migration
    {
        $migration = require self::directory().'/'.self::NAME.'.php';
        $this->assertInstanceOf(Migration::class, $migration);

        return $migration;
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function entry(array $columns): void
    {
        DB::table('api_activity_logs')->insert($columns + [
            'kind' => ApiActivityLog::KIND_REST, 'token_type' => ApiActivityLog::TOKEN_USER, 'token_id' => 1, 'token_name' => 'CI',
            'engine_id' => 0, 'method' => 'GET', 'path' => '/api/admin/users', 'status' => '200', 'duration_ms' => 3, 'created_at' => now(),
        ]);
    }

    /**
     * The `(admin_id, created_at)` index's columns, null when there is none.
     *
     * @return list<string>|null
     */
    private function adminIndex(): ?array
    {
        foreach (Schema::getIndexes('api_activity_logs') as $index) {
            if (($index['columns'][0] ?? null) === 'admin_id') {
                return $index['columns'];
            }
        }

        return null;
    }

    private function nullable(string $column): bool
    {
        foreach (Schema::getColumns('api_activity_logs') as $definition) {
            if ($definition['name'] === $column) {
                return (bool) $definition['nullable'];
            }
        }
        $this->fail("No {$column} column.");
    }

    /**
     * @return array{0: list<string>, 1: string, 2: list<string>}|null
     */
    private function userForeignKey(): ?array
    {
        foreach (Schema::getForeignKeys('api_activity_logs') as $key) {
            if ($key['columns'] === ['user_id']) {
                return [$key['columns'], $key['foreign_table'], $key['foreign_columns']];
            }
        }

        return null;
    }
}
