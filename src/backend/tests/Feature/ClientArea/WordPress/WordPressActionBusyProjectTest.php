<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A plugin or theme install or update of a busy project is refused with the busy 409 its synchronous siblings get,
 * before anything is queued: accepted, it would fail a moment later with a "failed" notification. A backup asked for
 * while such an action is queued or running is refused the same way, since it would make the action fail.
 */
final class WordPressActionBusyProjectTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string BUSY = 'The project is busy with another operation. Please try again later.';

    private User $user;

    private Application $site;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->user = User::factory()->create();
        $this->site = $this->syncedApplication($this->user, 'wpsite');
        $this->site->update(['type' => Application::TYPE_WORDPRESS]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74 -> index
            'engine.example.com/api/projects/wpsite/wp/plugins?*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/installed*' => Http::response(['data' => ['installed' => false]]),
            'engine.example.com/api/projects/wpsite/wp/plugins/*/installed*' => Http::response(['data' => ['installed' => true]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:245
            'engine.example.com/api/projects/wpsite/wp/themes/oceanwp/installed*' => Http::response(['data' => ['installed' => false]]),
            'engine.example.com/api/projects/wpsite/wp/themes/*/installed*' => Http::response(['data' => ['installed' => true]]),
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
     * @return array<string, array{string, string}>
     */
    public static function actions(): array
    {
        return [
            'a plugin update' => ['PUT', 'plugins/classic-editor/update'],
            'a theme update' => ['PUT', 'themes/twentytwentyfive/update'],
            'a plugin install' => ['POST', 'plugins/new/akismet/install'],
            'a theme install' => ['POST', 'themes/new/oceanwp/install'],
        ];
    }

    #[DataProvider('actions')]
    public function test_an_action_during_a_backup_is_the_busy_409_and_queues_nothing(string $method, string $action): void
    {
        $this->activeEngineTasks = [$this->task('CreateBackup', 'wpsite')];

        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->action($method, $action)->assertStatus(409)->assertJsonPath('message', self::BUSY);

        Queue::assertNotPushed(RunWordPressActionJob::class);
        $this->assertSame(0, WordPressAsyncStatus::query()->count());
        $this->assertSame(0, ActivityLog::query()->count());
    }

    /**
     * @return array<string, array{string, string, array<string, string>}>
     */
    public static function holdingTasks(): array
    {
        return [
            'its restore' => ['RestoreBackup', 'wpsite', []],
            'its deploy' => ['RebuildProject', 'wpsite', []],
            'a project copy made from it' => ['CopyProject', 'other', ['from' => 'wpsite']],
            'a staging copy made from it' => ['CreateStaging', 'wpsitestg', ['source' => 'wpsite']],
            'a push onto it' => ['PushState', 'wpsite', ['source' => 'wpsitestg']],
            'a push onto its staging copy' => ['PushState', 'wpsitestg', ['source' => 'wpsite']],
        ];
    }

    /**
     * @param  array<string, string>  $details
     */
    #[DataProvider('holdingTasks')]
    public function test_every_task_the_engine_refuses_wordpress_writes_beside_makes_it_busy(string $job, string $project, array $details): void
    {
        $this->activeEngineTasks = [$this->task($job, $project, $details)];

        $this->action('PUT', 'plugins/classic-editor/update')->assertStatus(409);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function harmlessTasks(): array
    {
        return [
            "another project's backup" => ['CreateBackup', 'other'],
            'a task of the project that lets WordPress writes through' => ['DeleteBackup', 'wpsite'],
        ];
    }

    #[DataProvider('harmlessTasks')]
    public function test_a_task_that_does_not_hold_the_project_lets_the_action_through(string $job, string $project): void
    {
        $this->activeEngineTasks = [$this->task($job, $project)];

        $this->action('PUT', 'plugins/classic-editor/update')->assertStatus(202);
    }

    public function test_an_engine_that_cannot_list_its_tasks_leaves_the_action_to_the_queue(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index
            'engine.example.com/api/tasks*' => fn () => throw new ConnectionException('timed out'),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:245
            'engine.example.com/api/projects/wpsite/wp/themes/*' => Http::response(['data' => ['installed' => true]]),
        ]);

        $this->action('PUT', 'themes/twentytwentyfive/update')->assertStatus(202);
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function lockedActions(): array
    {
        return [
            'a theme update' => ['themes/twentytwentyfive/update', []],
            'a core update' => ['update', ['version' => '7.2']],
        ];
    }

    /**
     * Of a backup and an action asked for at once, the second sees the first.
     *
     * @param  array<string, string>  $body
     */
    #[DataProvider('lockedActions')]
    public function test_the_check_and_the_claim_hold_the_backup_start_lock(string $action, array $body): void
    {
        $held = null;
        $this->activeEngineTasks = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index
            'engine.example.com/api/tasks*' => function () use (&$held) {
                $held = ! Cache::lock(BackupService::START_LOCK.$this->site->id, 5)->get();

                // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index
                return Http::response(['data' => []]);
            },
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:245
            'engine.example.com/api/projects/wpsite/wp/themes/*' => Http::response(['data' => ['installed' => true]]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        $this->action('PUT', $action, $body)->assertStatus(202);

        $this->assertTrue($held);
    }

    public function test_a_backup_that_starts_while_a_core_update_is_checked_stops_the_update(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core?*' => function () {
                app(BackupService::class)->start($this->site, true, true);
                $this->activeEngineTasks = [$this->task('CreateBackup', 'wpsite')];

                // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
                return Http::response(['data' => ['installed' => true, 'version' => '7.1.4', 'state' => 'installed']]);
            },
        ]);

        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:161 (the refusal's message)
        $this->action('PUT', 'update', ['version' => '7.2'])->assertStatus(409)->assertJsonPath('message', self::BUSY);

        Queue::assertNotPushed(RunWordPressActionJob::class);
        $this->assertSame(0, WordPressAsyncStatus::query()->count());
    }

    public function test_a_backup_right_after_a_core_update_was_queued_is_refused(): void
    {
        $this->fakeEngineWordPressCore('wpsite');
        $this->action('PUT', 'update', ['version' => '7.2'])->assertStatus(202);

        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->backup()->assertStatus(409)->assertJsonPath('message', self::BUSY);
    }

    public function test_a_backup_right_after_an_install_was_queued_is_refused(): void
    {
        $this->action('POST', 'plugins/new/akismet/install')->assertStatus(202);

        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->backup()->assertStatus(409)->assertJsonPath('message', self::BUSY);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/backups'));

        WordPressAsyncStatus::query()->update(['status' => WordPressAsyncStatus::FINISHED]);
        $this->backup()->assertOk();
    }

    /** The backup a core update asks for is made although that update is pending, but not beside another action. */
    public function test_a_core_updates_own_backup_is_stopped_only_by_another_action(): void
    {
        $this->fakeEngineWordPressCore('wpsite');
        $this->action('POST', 'plugins/new/akismet/install')->assertStatus(202);

        $this->coreUpdateWithBackup()->assertStatus(409);
        $this->assertNull(WordPressAsyncStatus::query()->where('type', WordPressAsyncStatus::CORE)->first());

        WordPressAsyncStatus::query()->delete();
        $this->coreUpdateWithBackup()->assertStatus(202);
    }

    /**
     * @param  array<string, string>  $details
     * @return array<string, mixed>
     */
    private function task(string $job, string $project, array $details = []): array
    {
        return ['id' => 7, 'job_type' => 'App\\Jobs\\'.$job, 'status' => 'running', 'username' => $project, 'details' => $details === [] ? null : $details];
    }

    /**
     * @param  array<string, string>  $body
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function action(string $method, string $action, array $body = []): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73 (`POST themes/new/{slug}/install`, no body)
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        return $this->actingAs($this->user)->json($method, "/api/projects/{$this->site->id}/wordpress/{$action}", $body);
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function backup(): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
        return $this->actingAs($this->user)->postJson("/api/projects/{$this->site->id}/wordpress/backups", ['backupDirectory' => true, 'backupDatabase' => true]);
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function coreUpdateWithBackup(): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        return $this->actingAs($this->user)->putJson("/api/projects/{$this->site->id}/wordpress/update", ['version' => '7.2', 'create_backup' => true]);
    }
}
