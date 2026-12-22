<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\ClientArea\Projects\WordPressAsyncStatuses;
use PanelAlpha\ClientArea\Projects\WordPressService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The client's WordPress actions run on the install workers, not behind the
 * single long worker's queue, and a request for an item whose install or
 * update is still queued or running is refused with 409, before anything is
 * queued or logged: a second job would run WP-CLI on the same files again and
 * send its own notification.
 */
final class WordPressActionQueueTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244 (neither is installed yet)
            'engine.example.com/api/projects/*/wp/plugins/*/installed*' => Http::response(['data' => ['installed' => false]]),
        ]);
    }

    public function test_a_repeated_install_while_the_first_waits_is_refused_and_not_logged(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeNotInstalled();

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(202);
        foreach ([2, 3] as $request) {
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
            $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")
                ->assertStatus(409)
                ->assertJsonPath('message', sprintf(WordPressAsyncStatuses::ITEM_BUSY, 'plugin', 'akismet', 'installed'));
        }

        Queue::assertPushed(RunWordPressActionJob::class, 1);
        $this->assertSame(WordPressAsyncStatus::PENDING, WordPressAsyncStatus::query()->where('application_id', $application->id)->sole()->status);
        $this->assertSame(1, ActivityLog::query()->where('action', 'user.instance.plugin.install')->count());
    }

    public function test_a_repeated_theme_install_while_the_first_waits_is_refused_and_not_logged(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeNotInstalled();

        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73 (`POST themes/new/{slug}/install`, no body)
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/themes/new/oceanwp/install")->assertStatus(202);
        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73 (`POST themes/new/{slug}/install`, no body)
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/themes/new/oceanwp/install")
            ->assertStatus(409)
            ->assertJsonPath('message', sprintf(WordPressAsyncStatuses::ITEM_BUSY, 'theme', 'oceanwp', 'installed'));

        Queue::assertPushed(RunWordPressActionJob::class, 1);
        $this->assertSame(1, ActivityLog::query()->where('action', 'user.instance.theme.install')->count());
    }

    /**
     * Two requests whose checks overlap: the second one's install check
     * answers while the first is still being checked. Only one is queued.
     */
    public function test_of_two_installs_checked_at_the_same_time_only_one_is_queued(): void
    {
        [$user, $application] = $this->wordpressSite();
        $inner = null;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/akismet/installed*' => function () use ($application, &$inner) {
                if ($inner === null) {
                    $inner = 'started';
                    app(WordPressService::class)->installPlugin($application, ['slug' => 'akismet']);
                    $inner = 'queued';
                }

                // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
                return Http::response(['data' => ['plugin' => 'akismet', 'installed' => false]]);
            },
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(409);

        $this->assertSame('queued', $inner);
        Queue::assertPushed(RunWordPressActionJob::class, 1);
    }

    public function test_another_plugin_is_a_job_of_its_own_and_a_forced_repeat_is_refused(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeNotInstalled();

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(202);
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install", ['force' => true])->assertStatus(409);
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/hello-dolly/install")->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, 2);
    }

    public function test_the_same_install_is_queued_again_once_the_first_has_ended(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeNotInstalled();

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(202);
        // The worker frees the job's lock as it starts it, and the job ends failed.
        $first = Queue::pushed(RunWordPressActionJob::class)->sole();
        (new UniqueLock(app(Cache::class)))->release($first);
        WordPressAsyncStatus::query()->where('application_id', $application->id)->update(['status' => WordPressAsyncStatus::FAILED]);
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, 2);
    }

    public function test_an_install_whose_job_was_lost_long_ago_is_queued_again(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeNotInstalled();
        $this->pendingRow($application, WordPressAsyncStatus::PLUGIN, 'akismet', 'install', WordPressAsyncStatus::PENDING)
            ->forceFill(['updated_at' => now()->subSeconds(RunWordPressActionJob::TIMEOUT_SECONDS + 60)])->save();

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:69
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, 1);
    }

    public function test_a_core_update_while_another_is_queued_is_refused_and_not_logged(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeEngineWordPressCore('wpsite');

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '7.2'])->assertStatus(202);
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '7.2'])
            ->assertStatus(409)
            ->assertJsonPath('message', WordPressAsyncStatuses::CORE_BUSY);

        Queue::assertPushed(RunWordPressActionJob::class, 1);
        $this->assertSame(1, ActivityLog::query()->where('action', 'user.instance.wordpress.update')->count());
    }

    /**
     * The job's own lock ends as the worker starts it; the update still runs,
     * so a request then is refused too.
     */
    public function test_a_core_update_while_another_runs_is_refused(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeEngineWordPressCore('wpsite');
        $this->pendingRow($application, WordPressAsyncStatus::CORE, WordPressAsyncStatus::CORE, 'update', WordPressAsyncStatus::IN_PROGRESS);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '7.2'])->assertStatus(409);

        Queue::assertNothingPushed();
        $this->assertSame(WordPressAsyncStatus::IN_PROGRESS, WordPressAsyncStatus::query()->where('application_id', $application->id)->sole()->status);
    }

    public function test_a_refused_core_update_starts_no_backup(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeEngineWordPressCore('wpsite');
        $this->pendingRow($application, WordPressAsyncStatus::CORE, WordPressAsyncStatus::CORE, 'update', WordPressAsyncStatus::PENDING);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '7.2', 'create_backup' => true])->assertStatus(409);

        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/backups'));
        Queue::assertNothingPushed();
    }

    public function test_a_core_update_after_the_last_one_finished_is_queued(): void
    {
        [$user, $application] = $this->wordpressSite();
        $this->fakeEngineWordPressCore('wpsite');
        $this->pendingRow($application, WordPressAsyncStatus::CORE, WordPressAsyncStatus::CORE, 'update', WordPressAsyncStatus::FINISHED);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:26 (`{version}`)
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/update", ['version' => '7.2'])->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, 1);
    }

    public function test_wordpress_actions_run_on_the_install_workers_and_not_on_the_long_worker(): void
    {
        $job = new RunWordPressActionJob(1, RunWordPressActionJob::PLUGIN_INSTALL, 'finished', 'failed', ['slug' => 'akismet'], WordPressAsyncStatus::PLUGIN, 'akismet', 'install');
        $this->assertSame('wordpress', $job->queue);
        $this->assertSame('database-long', $job->connection);

        $readers = [];
        $program = null;
        foreach (preg_split('/\r?\n/', (string) file_get_contents(base_path('../config/supervisord.conf'))) ?: [] as $line) {
            if (preg_match('/^\[program:(.+)\]$/', trim($line), $m) === 1) {
                $program = $m[1];

                continue;
            }
            if ($program !== null && preg_match('/^command=\S+ \S+artisan queue:work (\S+) --queue=(\S+) /', trim($line), $m) === 1) {
                $readers[$program] = [$m[1], explode(',', $m[2])];
            }
        }

        $this->assertSame(['database-long', ['installs', 'wordpress']], $readers['queue-worker-installs'] ?? null);
        $this->assertNotContains('wordpress', $readers['queue-worker-long'][1] ?? []);
    }

    private function fakeNotInstalled(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            'engine.example.com/api/projects/wpsite/wp/plugins/*/installed*' => Http::response(['data' => ['installed' => false]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:245
            'engine.example.com/api/projects/wpsite/wp/themes/*/installed*' => Http::response(['data' => ['installed' => false]]),
        ]);
    }

    private function pendingRow(Application $application, string $type, string $name, string $action, string $status): WordPressAsyncStatus
    {
        return WordPressAsyncStatus::query()->create([
            'application_id' => $application->id,
            'type' => $type,
            'name' => $name,
            'action' => $action,
            'status' => $status,
        ]);
    }

    /**
     * @return array{User, Application}
     */
    private function wordpressSite(): array
    {
        $user = User::factory()->create();
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return [$user, $application];
    }
}
