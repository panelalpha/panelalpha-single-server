<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The client's WordPress actions run on the install workers, not behind the
 * single long worker's queue, and a repeated request for an action that is
 * still waiting adds no second job: each copy kept the item `pending` long
 * after the first one had installed it.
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

    public function test_a_repeated_install_while_the_first_waits_queues_no_second_job(): void
    {
        [$user, $application] = $this->wordpressSite();

        foreach ([1, 2, 3] as $request) {
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
            $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(202);
        }

        Queue::assertPushed(RunWordPressActionJob::class, 1);
        $this->assertSame(WordPressAsyncStatus::PENDING, WordPressAsyncStatus::query()->where('application_id', $application->id)->sole()->status);
    }

    public function test_an_install_with_other_options_is_a_job_of_its_own(): void
    {
        [$user, $application] = $this->wordpressSite();

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(202);
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install", ['force' => true])->assertStatus(202);
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/hello-dolly/install")->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, 3);
    }

    public function test_the_same_install_is_queued_again_once_the_first_has_started(): void
    {
        [$user, $application] = $this->wordpressSite();

        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(202);
        // The worker frees the lock as it starts the job.
        $first = Queue::pushed(RunWordPressActionJob::class)->sole();
        (new UniqueLock(app(Cache::class)))->release($first);
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/wordpress/plugins/new/akismet/install")->assertStatus(202);

        Queue::assertPushed(RunWordPressActionJob::class, 2);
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
