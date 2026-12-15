<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A rename writes the panel-owned `site_name`, which `installation-details`
 * prefers to WordPress's `blogname`. A finished restore drops it, so the
 * restored title is the one answered.
 */
class RestoreSiteNameTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function renamedSite(User $user): Application
    {
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS, 'site_name' => 'h28a-mut-2'])->save();

        return $application;
    }

    private function watch(Application $application, string $taskStatus): void
    {
        // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
        // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
        Http::fake([
            'engine.example.com/api/tasks/7' => Http::response(['data' => ['id' => 7, 'status' => $taskStatus, 'details' => ['action' => 'restore', 'backup_id' => 5]]]),
            'engine.example.com/api/projects/site1/backups/5' => Http::response(['data' => [
                'id' => 5, 'kind' => 'manual', 'note' => null, 'contents' => ['files' => true, 'databases' => true],
                'async_status' => ['backup' => 'completed', 'restore' => $taskStatus], 'error' => null, 'size_bytes' => 2048,
                'created_at' => '2026-12-10T02:00:00.000000Z', 'items' => [],
            ]]),
        ]);

        (new WatchBackupTaskJob(
            $application->id,
            7,
            5,
            'restore',
            'user.instance.backup.restore_finished',
            'user.instance.backup.restore_failed',
            ['id' => 5],
        ))->handle();
    }

    public function test_a_finished_restore_drops_the_cached_site_name(): void
    {
        $user = User::factory()->create();
        $application = $this->renamedSite($user);
        Notification::fake();

        $this->watch($application, 'completed');

        $this->assertNull($application->fresh()?->site_name);
    }

    public function test_a_failed_restore_keeps_the_site_name(): void
    {
        $user = User::factory()->create();
        $application = $this->renamedSite($user);
        Notification::fake();

        $this->watch($application, 'failed');

        $this->assertSame('h28a-mut-2', $application->fresh()?->site_name);
    }
}
