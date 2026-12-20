<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Debug Mode remembers the wp-config constants it added, so that turning it off
 * removes only those. A files restore replaces wp-config.php: the constants it
 * brings back are the site's own, and turning Debug Mode off keeps them.
 */
class DebugModeAfterRestoreTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const ADDED = ['WP_DEBUG_DISPLAY' => null, 'WP_DEBUG_LOG' => null];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Notification::fake();
    }

    public function test_switching_off_after_a_files_restore_keeps_the_constants_the_restore_brought_back(): void
    {
        $user = User::factory()->create();
        $application = $this->debuggedSite($user);

        $this->restore($user, $application, ['restoreDirectory' => true, 'restoreDatabase' => false], 'completed');
        $this->switchOff($user, $application);

        $this->assertSame([], $this->deletedConstants());
        $this->assertNull($application->fresh()?->debug_mode_restore);
    }

    public function test_switching_off_after_a_database_only_restore_still_removes_what_debug_mode_added(): void
    {
        $user = User::factory()->create();
        $application = $this->debuggedSite($user);

        $this->restore($user, $application, ['restoreDirectory' => false, 'restoreDatabase' => true], 'completed');
        $this->switchOff($user, $application);

        $this->assertSame(['WP_DEBUG_DISPLAY', 'WP_DEBUG_LOG'], $this->deletedConstants());
    }

    public function test_a_failed_files_restore_keeps_what_debug_mode_added(): void
    {
        $user = User::factory()->create();
        $application = $this->debuggedSite($user);

        $this->restore($user, $application, ['restoreDirectory' => true, 'restoreDatabase' => false], 'failed');

        $this->assertSame(self::ADDED, $application->fresh()?->debug_mode_restore);
    }

    private function debuggedSite(User $user): Application
    {
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS, 'debug_mode_restore' => self::ADDED])->save();

        return $application;
    }

    /**
     * @param  array<string, bool>  $parts
     */
    private function restore(User $user, Application $application, array $parts, string $taskStatus): void
    {
        Queue::fake();
        $backup = [
            'id' => 5, 'kind' => 'manual', 'note' => null, 'contents' => ['files' => true, 'databases' => true],
            'async_status' => ['backup' => 'completed', 'restore' => 'pending', 'task_id' => 7], 'error' => null, 'size_bytes' => 2048,
            'created_at' => '2026-12-10T02:00:00.000000Z', 'items' => [],
        ];
        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:211 -> BackupController::restore (202)
            'engine.example.com/api/projects/site1/backups/5/restore' => Http::response(['data' => $backup], 202),
            // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => $backup]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index (no restore of the project runs)
            'engine.example.com/api/projects/site1/backups' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
            'engine.example.com/api/tasks/7' => Http::response(['data' => ['id' => 7, 'status' => $taskStatus, 'details' => ['action' => 'restore', 'backup_id' => 5]]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:106 -> {data:{option,value}} (the site's `home`, read before a database restore)
            'engine.example.com/api/projects/site1/wp/options/home*' => Http::response(['data' => ['option' => 'home', 'value' => 'https://site1.example.com']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/backups/5/restore", $parts)->assertOk();

        $watchers = Queue::pushed(WatchBackupTaskJob::class);
        $this->assertCount(1, $watchers);
        $watchers->first()->handle();
    }

    private function switchOff(User $user, Application $application): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:258
            'engine.example.com/api/projects/site1/wp/config/*' => Http::response(['data' => ['constant' => 'WP_DEBUG', 'value' => 'false']]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-modes.api.ts:42 (`{status}`)
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/debug-mode", ['status' => false])->assertOk();
    }

    /**
     * @return list<string>
     */
    private function deletedConstants(): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => $request->method() === 'DELETE' && str_contains($request->url(), '/wp/config/'))
            ->map(fn (Request $request): string => basename((string) parse_url($request->url(), PHP_URL_PATH)))
            ->values()->all();
    }
}
