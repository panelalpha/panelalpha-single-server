<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A backup taken before a Change Domain holds the old domain in `home`,
 * `siteurl` and every link. The restore reads where the site answers before it starts, and its watcher runs
 * the Change Domain search-replace from the restored host back to it.
 *
 * Engine: core/app/Http/Controllers/User/BackupController.php,
 * core/app/Http/Controllers/User/Wp/WpSearchReplaceController.php.
 */
class RestoreKeepsSiteHostTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const PROJECT = 'engine.example.com/api/projects/site1';

    private function wordPressProject(User $user): Application
    {
        $application = $this->syncedApplication($user, 'site1');
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();

        return $application;
    }

    /**
     * @param  string  $before  the `home` option the restore reads before it starts
     * @param  string  $after  the `home` option its watcher reads once the restore ended
     */
    private function fakeEngine(string $before, string $after): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
        $homes = Http::sequence()
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            ->push(['data' => ['option' => 'home', 'value' => $before]])
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            ->push(['data' => ['option' => 'home', 'value' => $after]]);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/BackupController.php:137 -> BackupController::show
            self::PROJECT.'/backups/4' => Http::response(['data' => [
                'id' => 4,
                'username' => 'site1',
                'kind' => 'manual',
                'contents' => ['files' => true, 'databases' => true],
                'async_status' => ['backup' => 'completed'],
                'items' => [
                    ['id' => 9, 'details' => ['type' => 'files', 'name' => 'home', 'scope' => 'home']],
                    ['id' => 10, 'details' => ['type' => 'database', 'name' => 'site1_wp']],
                ],
            ]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:53 -> BackupController::index (no restore of the project runs)
            self::PROJECT.'/backups' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:211 -> BackupController::restore (202)
            self::PROJECT.'/backups/4/restore' => Http::response(['data' => ['id' => 4, 'async_status' => ['backup' => 'completed', 'restore' => 'pending', 'task_id' => 8]]], 202),
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            self::PROJECT.'/wp/options/home*' => $homes,
            // Engine: core/app/Http/Controllers/User/Wp/WpSearchReplaceController.php:68
            self::PROJECT.'/wp/search-replace*' => Http::response(['data' => ['search' => 'x', 'replacement' => 'y', 'message' => 'ok']]),
            // Engine: core/app/Http/Controllers/TaskController.php:222 -> show (the restore task ended)
            'engine.example.com/api/tasks/8' => Http::response(['data' => ['id' => 8, 'status' => 'completed']]),
        ]);
    }

    private function restoreAndWatch(User $user, Application $application, bool $database = true): WatchBackupTaskJob
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);

        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:143
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/backups/4/restore", [
            'restoreDirectory' => true,
            'restoreDatabase' => $database,
            'deleteExistingFiles' => true,
        ])->assertOk();

        $job = Queue::pushed(WatchBackupTaskJob::class)->first();
        $this->assertInstanceOf(WatchBackupTaskJob::class, $job);
        $job->handle();

        return $job;
    }

    private static function isSearchReplace(HttpRequest $request): bool
    {
        return str_contains($request->url(), '/wp/search-replace');
    }

    public function test_a_backup_from_before_a_domain_change_ends_on_the_domain_the_site_has_now(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressProject($user);
        $this->fakeEngine('https://new.example.com', 'https://old.example.com');

        $job = $this->restoreAndWatch($user, $application);

        $this->assertSame('new.example.com', $job->siteHost);
        Http::assertSent(static fn (HttpRequest $request): bool => self::isSearchReplace($request)
            && $request['search'] === 'old.example.com'
            && $request['replacement'] === 'new.example.com');
    }

    public function test_a_backup_of_the_same_domain_changes_no_address(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressProject($user);
        $this->fakeEngine('https://new.example.com', 'https://NEW.example.com/');

        $this->restoreAndWatch($user, $application);

        Http::assertNotSent(static fn (HttpRequest $request): bool => self::isSearchReplace($request));
    }

    public function test_a_files_only_restore_reads_and_changes_no_address(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressProject($user);
        $this->fakeEngine('https://new.example.com', 'https://old.example.com');

        $this->restoreAndWatch($user, $application, database: false);

        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/wp/options/home')
            || self::isSearchReplace($request));
    }
}
