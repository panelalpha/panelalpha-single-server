<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Jobs\Application\WatchBackupTaskJob;
use PanelAlpha\ClientArea\Jobs\Application\WatchPushJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A restore or a push replaces the site's database and its title. A project named after the title takes the new one,
 * so the panel shows the name WordPress runs; a project with a name of its own keeps it.
 */
final class SiteNameAfterReplaceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private User $user;

    private Application $site;

    /** WordPress's `blogname`, HTML-escaped as WordPress keeps it. */
    private string $title = 'Before';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Notification::fake();
        $this->user = User::factory()->create();
        $this->site = $this->syncedApplication($this->user, 'wpsite');
        $this->site->update(['type' => Application::TYPE_WORDPRESS, 'name' => 'Before', 'site_name' => 'Before']);
        Queue::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:134
            'engine.example.com/api/projects/*/wp/options/blogname*' => fn () => Http::response(['data' => ['option' => 'blogname', 'value' => $this->title]]),
            'engine.example.com/api/projects/*/wp/options/home*' => Http::response(['data' => ['option' => 'home', 'value' => 'https://wpsite.example.com']]),
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> TaskController::show
            'engine.example.com/api/tasks/7' => Http::response(['data' => ['id' => 7, 'status' => 'completed', 'details' => []]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:162 -> BackupController::show
            'engine.example.com/api/projects/wpsite/backups/5*' => Http::response(['data' => [
                'id' => 5, 'kind' => 'manual', 'note' => null, 'contents' => ['files' => true, 'databases' => true],
                'async_status' => ['backup' => 'completed', 'task_id' => 7], 'error' => null, 'size_bytes' => 2048,
                'created_at' => '2026-12-10T02:00:00.000000Z', 'items' => [['id' => 1, 'type' => 'home', 'name' => 'home'], ['id' => 2, 'type' => 'database', 'name' => 'wp']],
            ]]),
            // Engine: core/app/Http/Controllers/User/BackupController.php:105
            'engine.example.com/api/projects/wpsite/backups' => Http::response(['data' => []]),
        ]);
    }

    public function test_a_restored_title_becomes_the_projects_name(): void
    {
        $this->restore(database: true, title: 'Tom &amp; Jerry&#039;s');

        $this->assertSame("Tom & Jerry's", $this->site->name);
        $this->assertNull($this->site->site_name);

        $this->fakeEngineWordPressCore('wpsite');
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config?*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:53 -> index
            'engine.example.com/api/projects/wpsite/domains*' => Http::response(['data' => []]),
        ]);
        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:17
        // CA reads: src/frontend/client-area/src/views/projects/project/topbar/SetYourDomainModal.vue:542
        $this->actingAs($this->user)->getJson("/api/projects/{$this->site->id}/installation-details")
            ->assertOk()->assertJsonPath('data.site_name', "Tom & Jerry's");
    }

    /** The owner changed the title in wp-admin; the panel's own copy of it went with an earlier restore. */
    public function test_a_project_named_as_wordpress_is_follows_without_the_panels_copy(): void
    {
        $this->site->update(['site_name' => null]);

        $this->restore(database: true, title: 'After');

        $this->assertSame('After', $this->site->name);
    }

    public function test_a_name_of_its_own_stays(): void
    {
        $this->site->update(['name' => 'Client 12', 'site_name' => null]);

        $this->restore(database: true, title: 'After');

        $this->assertSame('Client 12', $this->site->name);
    }

    public function test_a_restore_of_the_files_alone_keeps_the_name(): void
    {
        $this->restore(database: false, title: 'After');

        $this->assertSame('Before', $this->site->name);
    }

    public function test_a_title_that_shows_nothing_does_not_replace_the_name(): void
    {
        $this->restore(database: true, title: "\u{200B}");

        $this->assertSame('Before', $this->site->name);
    }

    /**
     * @return array<string, array{bool, string, string|null}>
     */
    public static function pushes(): array
    {
        return [
            'with the database' => [true, 'After', null],
            'of the files alone' => [false, 'Before', 'Before'],
        ];
    }

    #[DataProvider('pushes')]
    public function test_a_pushed_title_becomes_the_live_projects_name(bool $database, string $name, ?string $siteName): void
    {
        $staging = Application::query()->create([
            'engine_id' => 1, 'engine_username' => 'wpsitestg', 'status' => 'active', 'type' => Application::TYPE_WORDPRESS,
            'name' => '(staging) Before', 'staging_of_id' => $this->site->id,
        ]);
        // Engine: core/app/Http/Controllers/User/StagingController.php:253-256 -> StagingController::push answers 202 with the target UserResource and a task_id
        Http::fake([
            'engine.example.com/api/projects/wpsitestg/push' => Http::response(['data' => $this->engineProject(10, 'wpsite'), 'task_id' => 7], 202),
            // Engine: core/app/Http/Controllers/UserController.php:1310 -> show
            'engine.example.com/api/projects/wpsite' => Http::response(['data' => $this->engineProject(10, 'wpsite')]),
        ]);

        $this->actingAs($this->user)
            // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:69
            ->putJson("/api/projects/{$staging->id}/push-to-live", ['overwrite_files' => true, 'push_db' => $database])
            ->assertOk();
        $this->title = 'After';
        Queue::pushed(WatchPushJob::class)->sole()->handle(app(ApplicationSynchronizer::class));

        $live = $this->site->refresh();
        $this->assertSame([$name, $siteName], [$live->name, $live->site_name]);
        $this->assertSame('(staging) Before', $staging->fresh()?->name);
    }

    private function restore(bool $database, string $title): void
    {
        $this->actingAs($this->user)
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131
            ->putJson("/api/projects/{$this->site->id}/wordpress/backups/5/restore", ['restoreDirectory' => true, 'restoreDatabase' => $database])
            ->assertOk();
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/backups/5/restore'));
        $this->title = $title;

        Queue::pushed(WatchBackupTaskJob::class)->sole()->handle();
        $this->site->refresh();
    }
}
