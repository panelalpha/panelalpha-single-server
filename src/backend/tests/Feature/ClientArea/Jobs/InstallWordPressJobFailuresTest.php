<?php

namespace Tests\Feature\ClientArea\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Contracts\ProjectLimits;
use PanelAlpha\ClientArea\Contracts\WordPressBlacklist;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\WordPressSiteCreated;
use PanelAlpha\ClientArea\Hosting\DocumentRootResolver;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\RunState;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Exceptions\EngineNotConfiguredException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The failure paths of `InstallWordPressJob`: no install to run, the Engine
 * refuses the core download, answers the database and user steps without
 * names, hiccups while the job waits for the project's create task, fails the
 * rollback, the theme or the sync after the install.
 *
 * Contract: a failed install drops what the run created, marks the install
 * `failed` with the Engine message and sends `installation_failed`; a theme or
 * sync failure after a good install never turns it into a failure, and a
 * theme the plan forbids (`WordPressBlacklist`) is not installed.
 */
class InstallWordPressJobFailuresTest extends TestCase
{
    use JobFixtures, RefreshDatabase;

    /** @var list<string> Engine calls by "METHOD /path" */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Event::fake([ClientAreaNotificationRequested::class]);
    }

    /**
     * The Engine of a classic project `site1` that answers the whole install
     * chain; `$overrides` replaces the answer of one step ("METHOD path-suffix").
     *
     * @param  array<string, mixed>  $overrides  a response, or a closure taking the request
     */
    private function fakeEngine(array $overrides = []): void
    {
        $this->configureEngine();
        Http::fake(function (Request $request) use ($overrides) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $this->calls[] = $request->method().' '.$path;
            foreach ($overrides as $suffix => $answer) {
                [$method, $tail] = explode(' ', $suffix, 2);
                if ($method === $request->method() && str_ends_with($path, $tail)) {
                    return $answer instanceof \Closure ? $answer($request) : $answer;
                }
            }

            if ($path === '/api/tasks') {
                // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (status=active, no task runs)
                return Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]]);
            }
            if (str_ends_with($path, '/wp/core/download')) {
                // Engine: core/app/System/Project/PhpHosting/WordPress/Core.php:173-177 -> download (WpCoreController.php:187)
                return Http::response(['data' => ['version' => '6.8.1', 'locale' => 'en_US', 'path' => '/home/site1/site1.example.com/public_html']]);
            }
            if ($request->method() === 'POST' && str_ends_with($path, '/mysql/databases')) {
                // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:117-177 -> store (prefixed `database`)
                return Http::response(['data' => ['id' => 5, 'user_id' => 10, 'database' => 'site1_'.$request['name']]], 201);
            }
            if ($request->method() === 'POST' && str_ends_with($path, '/mysql/users')) {
                // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:105-129 -> store (prefixed `user`)
                return Http::response(['data' => ['id' => 6, 'user_id' => 10, 'user' => 'site1_'.$request['name']]], 201);
            }
            if (str_contains($path, '/mysql/privileges/')) {
                // Engine: core/app/Http/Controllers/User/Mysql/PrivilegesController.php:86-113 -> update
                return Http::response(['success' => true]);
            }
            if (str_ends_with($path, '/mysql/server-info')) {
                // Engine: core/app/Http/Controllers/User/MysqlController.php:38-46 -> serverInfo
                return Http::response(['data' => ['host' => 'database-users.shared-hosting.palocal', 'port' => '3306']]);
            }
            if ($request->method() === 'DELETE') {
                // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:198-220 -> destroy (UserController.php:150-161 alike)
                return Http::response(['data' => ['id' => 5]]);
            }
            if (str_contains($path, '/projects/all')) {
                // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
                return Http::response(['data' => [$this->engineProject(10, 'site1')]]);
            }
            if (str_ends_with($path, '/domains')) {
                // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list (the main domain's document root)
                return Http::response(['data' => [['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['document_root' => '/site1.example.com/public_html']]]]);
            }

            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:126 -> store; WpCoreController.php:241 -> install; WpThemeController.php:292/339 (`{data:{message}}`)
            return Http::response(['data' => ['message' => 'Success.']]);
        });
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function application(array $params = [], string $status = WordPressInstall::IN_PROGRESS, string $username = 'site1'): Application
    {
        $application = $this->bareApplication(['engine_username' => $username]);
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => $status,
            'params' => $params + [
                'url' => 'https://site1.example.com',
                'title' => 'My blog',
                'admin_user' => 'admin',
                'admin_email' => 'owner@example.com',
                'admin_password' => 'Secret-pass-1',
                'locale' => null,
                'version' => null,
                'dir' => '',
                'db_prefix' => 'wp_',
                'theme' => null,
            ],
        ]);

        return $application;
    }

    private function runJob(Application $application): void
    {
        (new InstallWordPressJob($application->id))->handle(app(ApplicationSynchronizer::class), app(DocumentRootResolver::class));
    }

    private function install(Application $application): WordPressInstall
    {
        return WordPressInstall::query()->where('application_id', $application->id)->firstOrFail();
    }

    /**
     * @return list<string>
     */
    private function callsMatching(string $pattern): array
    {
        return array_values(array_filter($this->calls, static fn (string $call): bool => preg_match($pattern, $call) === 1));
    }

    public function test_a_project_without_a_running_install_is_left_alone(): void
    {
        $plain = $this->bareApplication();
        $finished = $this->application(status: WordPressInstall::FINISHED, username: 'site2');
        $this->fakeEngine();

        $this->runJob($plain);
        $this->runJob($finished);
        (new InstallWordPressJob($plain->id))->failed();

        $this->assertSame([], $this->calls);
        $this->assertSame(WordPressInstall::FINISHED, $this->install($finished)->status);
        $this->assertNotNotified();
    }

    public function test_a_core_download_refusal_fails_the_install_without_a_rollback(): void
    {
        $application = $this->application();
        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:187 -> download (a refusal that is not the 409 of an earlier download)
        $this->fakeEngine(['POST /wp/core/download' => Http::response(['message' => 'The disk quota is used up.'], 403)]);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertSame('The disk quota is used up.', $this->install($application)->error);
        $this->assertSame([], $this->callsMatching('#^(POST|PUT|DELETE) .*/mysql/#'));
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true, 'The disk quota is used up.');
    }

    /**
     * The Engine's 422 names the project's home, which the Client Area must not
     * see; the install's stored failure, and the project's warning built from
     * it, keep the reason with only the path cut.
     */
    public function test_a_core_download_422_naming_a_path_keeps_the_engine_reason_without_the_path(): void
    {
        $application = $this->application();
        // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:187 -> download (WP-CLI's refusal as a 422 `{message}`)
        $this->fakeEngine(['POST /wp/core/download' => Http::response(['message' => "Error: Insufficient permission to create directory '/home/site1/site1.example.com/public_html/'."], 422)]);

        $this->runJob($application);

        $reason = "Error: Insufficient permission to create directory '[path]'.";
        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertSame($reason, $this->install($application)->error);
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true, $reason);
        $this->assertSame(['The installation failed: '.$reason], RunState::warnings($application->fresh()));
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function tooSmallDiskProvider(): array
    {
        return [
            // A new project the Engine has not measured yet: its configured limit (MB).
            'configured 260 MB limit' => [['config' => ['disk_space_limit' => 260]], 260],
            // Measured: 450 MB limit with 200 MB used leaves 250 MB.
            'measured, 250 MB free' => [['disk' => ['total_bytes' => 200 * 1024 * 1024, 'limit_bytes' => 450 * 1024 * 1024]], 250],
            // Measured without a limit in the figures: the configured one.
            'measured, configured 260 MB limit' => [['disk' => ['total_bytes' => 0, 'limit_bytes' => null], 'config' => ['disk_space_limit' => 260]], 260],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('tooSmallDiskProvider')]
    public function test_a_disk_limit_too_small_for_wordpress_fails_the_install_before_any_engine_write(array $payload, int $freeMegabytes): void
    {
        $application = $this->application();
        $application->forceFill(['engine_payload' => $payload])->save();
        $this->fakeEngine();

        $this->runJob($application);

        $message = sprintf(InstallWordPressJob::NOT_ENOUGH_DISK, $freeMegabytes);
        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertSame($message, $this->install($application)->error);
        $this->assertSame([], $this->callsMatching('#^(POST|PUT|DELETE) #'));
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true, $message);
    }

    public function test_a_brand_new_project_without_mirrored_figures_is_checked_against_the_plans_disk_limit(): void
    {
        // A project the sync has not mirrored yet: no `disk`, no `config` (#403).
        $application = $this->application();
        $application->forceFill(['engine_payload' => []])->save();
        $this->app->instance(ProjectLimits::class, new class implements ProjectLimits
        {
            public function ceilings(Application $application): array
            {
                return ['disk_space_limit' => 260];
            }

            public function update(Application $application, array $values): array
            {
                return [];
            }
        });
        $this->fakeEngine();

        $this->runJob($application);

        $message = sprintf(InstallWordPressJob::NOT_ENOUGH_DISK, 260);
        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertSame($message, $this->install($application)->error);
        $this->assertSame([], $this->callsMatching('#^(POST|PUT|DELETE) #'));
    }

    public function test_a_disk_limit_with_room_for_wordpress_installs(): void
    {
        $application = $this->application();
        $application->forceFill(['engine_payload' => ['disk' => ['total_bytes' => 10 * 1024 * 1024, 'limit_bytes' => 450 * 1024 * 1024]]])->save();
        $this->fakeEngine();

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
    }

    public function test_a_core_download_that_does_not_end_in_time_fails_the_install_with_the_reason(): void
    {
        $application = $this->application();
        $this->fakeEngine(['POST /wp/core/download' => function () {
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:187 -> download (no answer: the unpack stalls on a full quota until the panel's HTTP timeout)
            throw new ConnectionException('cURL error 28: Operation timed out after 300000 milliseconds');
        }]);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertSame(InstallWordPressJob::CORE_DOWNLOAD_STUCK, $this->install($application)->error);
        $this->assertSame([], $this->callsMatching('#^(POST|PUT|DELETE) .*/mysql/#'));
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true, InstallWordPressJob::CORE_DOWNLOAD_STUCK);
    }

    public function test_a_core_download_cut_off_by_a_restart_is_not_told_as_a_five_minute_stall(): void
    {
        // A reboot 33 s into the download, in a run with no queue to hand it
        // back to: a dropped connection is the restart retry's, not a later run's.
        $application = $this->application();
        $this->fakeEngine(['POST /wp/core/download' => function () {
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:187 -> download (the host restarted: the connection is dropped without an answer)
            throw new ConnectionException('cURL error 52: Empty reply from server');
        }]);
        Queue::fake();

        $this->runJob($application);

        Queue::assertNothingPushed();
        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertSame(InstallWordPressJob::SERVER_NOT_ANSWERING, $this->install($application)->error);
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true, InstallWordPressJob::SERVER_NOT_ANSWERING);
    }

    /**
     * The server answered 503 in the middle of the install (a control panel
     * busy creating the account answers so once its API times out): what the
     * run created is dropped and the install runs again a few minutes later,
     * staying `in_progress`, instead of failing at once.
     */
    public function test_a_server_that_does_not_answer_in_time_queues_the_install_again_after_a_rollback(): void
    {
        $application = $this->application();
        $this->fakeEngine([
            // Engine: core/app/Exceptions/Handler.php:114 (-> 503 {message}: the server did not answer in time)
            'POST /wp/config' => Http::response(['message' => EngineText::SAFE_UNAVAILABLE], 503),
        ]);
        Queue::fake();

        $this->runJob($application);

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::IN_PROGRESS, $install->status);
        $this->assertNull($install->error);
        $this->assertSame(1, $install->params[InstallWordPressJob::SERVER_RETRIES] ?? null);
        $this->assertQueuedAgainAfter(InstallWordPressJob::SERVER_RETRY_DELAYS[0]);
        $this->assertCount(2, $this->callsMatching('#^DELETE /api/projects/site1/mysql/(users|databases)/site1_wp#'), 'the run is rolled back');
        $this->assertNotNotified();
    }

    public function test_the_second_run_without_an_answer_waits_longer(): void
    {
        $application = $this->application([InstallWordPressJob::SERVER_RETRIES => 1]);
        $this->fakeEngine([
            // Engine: core/app/Exceptions/Handler.php:114 (-> 503 {message}: the server did not answer in time)
            'POST /wp/core/install' => Http::response(['message' => EngineText::SAFE_UNAVAILABLE], 503),
        ]);
        Queue::fake();

        $this->runJob($application);

        $this->assertSame(2, $this->install($application)->params[InstallWordPressJob::SERVER_RETRIES] ?? null);
        $this->assertQueuedAgainAfter(InstallWordPressJob::SERVER_RETRY_DELAYS[1]);
        $this->assertNotNotified();
    }

    public function test_an_install_whose_every_run_found_no_answer_fails_with_the_reason(): void
    {
        $application = $this->application([InstallWordPressJob::SERVER_RETRIES => count(InstallWordPressJob::SERVER_RETRY_DELAYS)]);
        $this->fakeEngine([
            // Engine: core/app/Exceptions/Handler.php:114 (-> 503 {message}: the server did not answer in time)
            'POST /wp/config' => Http::response(['message' => EngineText::SAFE_UNAVAILABLE], 503),
        ]);
        Queue::fake();

        $this->runJob($application);

        Queue::assertNothingPushed();
        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertSame(EngineText::SAFE_UNAVAILABLE, $this->install($application)->error);
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true, EngineText::SAFE_UNAVAILABLE);
    }

    public function test_an_install_that_finishes_on_a_later_run_keeps_no_retry_count(): void
    {
        $application = $this->application([InstallWordPressJob::SERVER_RETRIES => 1, InstallWordPressJob::ENGINE_UPDATE_RETRIES => 3]);
        $this->fakeEngine();

        $this->runJob($application);

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FINISHED, $install->status);
        $this->assertArrayNotHasKey(InstallWordPressJob::SERVER_RETRIES, $install->params);
        $this->assertArrayNotHasKey(InstallWordPressJob::ENGINE_UPDATE_RETRIES, $install->params);
    }

    /**
     * An Engine whose update replaces its code refuses every call for a few
     * minutes: the run is rolled back and queued again after the Engine's
     * `Retry-After`, without using up the runs a server that does not answer
     * gets.
     */
    public function test_an_engine_being_updated_queues_the_install_again_after_its_retry_after(): void
    {
        $application = $this->application([InstallWordPressJob::SERVER_RETRIES => count(InstallWordPressJob::SERVER_RETRY_DELAYS)]);
        $this->fakeEngine([
            // Engine: core/app/Http/Controllers/SystemController.php:600-602 -> update (503 `engine_updating` with Retry-After while the update replaces the code)
            'POST /wp/config' => Http::response(['message' => 'The engine is being updated. Try again in a minute.', 'code' => 'engine_updating'], 503, ['Retry-After' => '30']),
        ]);
        Queue::fake();

        $this->runJob($application);

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::IN_PROGRESS, $install->status);
        $this->assertNull($install->error);
        $this->assertSame(1, $install->params[InstallWordPressJob::ENGINE_UPDATE_RETRIES] ?? null);
        $this->assertQueuedAgainAfter(InstallWordPressJob::ENGINE_UPDATE_RETRY_SECONDS);
        $this->assertCount(2, $this->callsMatching('#^DELETE /api/projects/site1/mysql/(users|databases)/site1_wp#'), 'the run is rolled back');
        $this->assertNotNotified();
    }

    public function test_an_engine_refusing_as_updating_for_longer_than_an_update_lasts_is_a_server_that_does_not_answer(): void
    {
        $application = $this->application([InstallWordPressJob::ENGINE_UPDATE_RETRIES => intdiv(InstallWordPressJob::ENGINE_UPDATE_MAX_SECONDS, InstallWordPressJob::ENGINE_UPDATE_RETRY_SECONDS)]);
        $this->fakeEngine([
            // Engine: core/app/Http/Controllers/SystemController.php:600-602 -> update (503 `engine_updating` with Retry-After while the update replaces the code)
            'POST /wp/config' => Http::response(['message' => 'The engine is being updated. Try again in a minute.', 'code' => 'engine_updating'], 503, ['Retry-After' => '30']),
        ]);
        Queue::fake();

        $this->runJob($application);

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::IN_PROGRESS, $install->status);
        $this->assertSame(1, $install->params[InstallWordPressJob::SERVER_RETRIES] ?? null);
        $this->assertQueuedAgainAfter(InstallWordPressJob::SERVER_RETRY_DELAYS[0]);
    }

    private function assertQueuedAgainAfter(int $seconds): void
    {
        Queue::assertPushed(InstallWordPressJob::class, 1);
        Queue::assertPushed(InstallWordPressJob::class, fn (InstallWordPressJob $job): bool => $job->delay === $seconds && ! $job->finishing);
    }

    public function test_the_engine_answering_the_database_and_user_without_names_falls_back_to_the_prefixed_names(): void
    {
        $application = $this->application();
        $this->fakeEngine([
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:117-177 -> store (an answer without `database`)
            'POST /mysql/databases' => Http::response(['data' => []], 201),
            // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:105-129 -> store (an answer without `user`)
            'POST /mysql/users' => Http::response(['data' => []], 201),
        ]);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
        $this->assertCount(1, $this->callsMatching('#^PUT /api/projects/site1/mysql/privileges/site1_wp[a-z0-9]{6}/site1_wp[a-z0-9]{6}$#'));
    }

    public function test_an_unreachable_engine_while_waiting_for_the_create_task_is_waited_out(): void
    {
        $application = $this->application();
        $polls = 0;
        $this->fakeEngine(['GET /api/tasks' => function () use (&$polls) {
            if ($polls++ === 0) {
                throw new ConnectionException('Engine down');
            }

            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (status=active, no task runs any more)
            return Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]]);
        }]);

        $this->runJob($application);

        $this->assertSame(2, $polls);
        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
    }

    public function test_a_failing_theme_does_not_fail_a_good_install(): void
    {
        $application = $this->application(['theme' => 'astra']);
        // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:292 -> install (the theme cannot be installed)
        $this->fakeEngine(['POST /wp/themes/install' => Http::response(['message' => 'The theme does not exist.'], 500)]);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
        $this->assertNotified(InstallWordPressJob::FINISHED_TYPE, false);
    }

    public function test_a_theme_the_plan_forbids_is_left_out_of_a_good_install(): void
    {
        // The paid edition binds the plan's lists; Community forbids nothing.
        $this->app->instance(WordPressBlacklist::class, new class implements WordPressBlacklist
        {
            public function pluginsNotToActivate(Application $application): array
            {
                return [];
            }

            public function pluginsNotToInstall(Application $application): array
            {
                return [];
            }

            public function themesNotToInstall(Application $application): array
            {
                return ['astra'];
            }
        });
        $application = $this->application(['theme' => 'Astra']);
        $this->fakeEngine();

        $this->runJob($application);

        $this->assertSame([], $this->callsMatching('#/wp/themes#'));
        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
        $this->assertNotified(InstallWordPressJob::FINISHED_TYPE, false);
    }

    public function test_a_failing_project_listing_does_not_fail_a_good_install(): void
    {
        $application = $this->application();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll (the sync after the install fails)
        $this->fakeEngine(['GET /api/projects/all' => Http::response(['message' => 'boom'], 500)]);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
        $this->assertNotified(InstallWordPressJob::FINISHED_TYPE, false);
    }

    public function test_a_rollback_that_cannot_delete_what_the_run_created_still_ends_the_install(): void
    {
        $application = $this->application();
        // A DELETE path ends in the generated name, so any DELETE fails.
        $this->fakeEngine([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:126 -> store (the config step fails)
            'POST /wp/config' => Http::response(['message' => 'Could not write wp-config.php.'], 500),
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:198-220 -> destroy (the rollback delete fails)
            'DELETE ' => Http::response(['message' => 'boom'], 500),
        ]);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertSame('Could not write wp-config.php.', $this->install($application)->error);
        $this->assertCount(2, $this->callsMatching('#^DELETE /api/projects/site1/mysql/(users|databases)/site1_wp#'), 'both deletes were tried');
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true, 'Could not write wp-config.php.');
    }

    /**
     * A project whose Engine the panel cannot reach (here Engine 2 on a one-Engine panel, as a worker with
     * a stale resolver sees it) also fails in the rollback; that must not hide the reason.
     */
    public function test_an_engine_the_panel_cannot_reach_fails_the_install_with_its_reason(): void
    {
        $application = $this->application();
        $application->forceFill(['engine_id' => 2])->save();
        $this->fakeEngine();

        $this->runJob($application);

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FAILED, $install->status);
        $this->assertStringContainsString('Engine #2 is not configured', (string) $install->error);
        $this->assertNotSame(InstallWordPressJob::GENERIC_FAILURE, $install->error);
        $this->assertSame([], $this->calls);
    }

    public function test_an_engine_failure_that_ends_the_job_keeps_the_engine_text(): void
    {
        $application = $this->application();
        $this->fakeEngine();

        (new InstallWordPressJob($application->id))->failed(new EngineNotConfiguredException('No Engine is configured.'));

        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertSame('No Engine is configured.', $this->install($application)->error);
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true, 'No Engine is configured.');
    }

    public function test_any_other_failure_that_ends_the_job_shows_the_generic_text_and_logs_the_reason(): void
    {
        $application = $this->application();
        $this->fakeEngine();
        Log::spy();

        (new InstallWordPressJob($application->id))->failed(new \RuntimeException('Internal detail /var/x'));

        $this->assertSame(InstallWordPressJob::GENERIC_FAILURE, $this->install($application)->error);
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $message === 'WordPress installation failed'
            && $context['application_id'] === $application->id
            && $context['error'] === 'Internal detail /var/x')->once();
    }

    public function test_a_typed_database_the_project_already_has_is_reused_and_kept_on_a_failure(): void
    {
        $application = $this->application(['db_name' => 'blog']);
        $this->fakeEngine([
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:60 -> index (the project already has `site1_blog`)
            'GET /mysql/databases' => Http::response(['data' => [['id' => 5, 'user_id' => 10, 'database' => 'site1_blog']]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:126 -> store (the config step fails)
            'POST /wp/config' => Http::response(['message' => 'Could not write wp-config.php.'], 500),
        ]);

        $this->runJob($application);

        $this->assertSame([], $this->callsMatching('#^POST .*/mysql/databases$#'), 'the existing database is not created again');
        $this->assertCount(1, $this->callsMatching('#^PUT /api/projects/site1/mysql/privileges/site1_wp[a-z0-9]{6}/site1_blog$#'));
        $this->assertSame([], $this->callsMatching('#^DELETE .*/mysql/databases/#'), 'a database the run did not create is never dropped');
        $this->assertCount(1, $this->callsMatching('#^DELETE .*/mysql/users/#'));
    }

    public function test_a_typed_database_the_project_does_not_have_is_created_under_that_name(): void
    {
        $application = $this->application(['db_name' => 'blog']);
        $this->fakeEngine([
            // Engine: core/app/Http/Controllers/User/Mysql/DatabaseController.php:60 -> index (no database yet)
            'GET /mysql/databases' => Http::response(['data' => [['id' => 6, 'user_id' => 10, 'database' => 'site1_other']]]),
        ]);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/mysql/databases')
            && $request['name'] === 'blog');
    }

    /**
     * The container restarted after WordPress was installed but before the
     * notifications went out, on its last try: the restarted worker fails the job,
     * and the steps after the install run again without installing anything.
     */
    public function test_a_job_cut_off_after_the_install_finished_queues_the_remaining_steps_once(): void
    {
        $application = $this->application(status: WordPressInstall::FINISHED);
        $this->fakeEngine();
        Queue::fake();
        $created = 0;
        Event::listen(WordPressSiteCreated::class, static function () use (&$created): void {
            $created++;
        });

        (new InstallWordPressJob($application->id))->failed(new MaxAttemptsExceededException('InstallWordPressJob has been attempted too many times.'));

        Queue::assertPushedOn(InstallWordPressJob::INSTALLS_QUEUE, InstallWordPressJob::class, static fn (InstallWordPressJob $job): bool => $job->applicationId === $application->id);
        $this->assertNotNotified();

        $resumed = Queue::pushed(InstallWordPressJob::class)->first();
        $this->assertInstanceOf(InstallWordPressJob::class, $resumed);
        $resumed->handle(app(ApplicationSynchronizer::class), app(DocumentRootResolver::class));

        $this->assertSame([], $this->callsMatching('#^(POST|PUT|DELETE) #'), 'WordPress is not installed again');
        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
        $this->assertSame(1, $created);
        $this->assertNotified(InstallWordPressJob::FINISHED_TYPE, false);
        $this->assertCount(1, Event::dispatched(ClientAreaNotificationRequested::class));

        // A resumed run that is cut off too is not queued again.
        $resumed->failed(new MaxAttemptsExceededException('InstallWordPressJob has been attempted too many times.'));
        Queue::assertPushed(InstallWordPressJob::class, 1);
        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
    }

    public function test_a_job_cut_off_before_the_install_finished_fails_it_visibly(): void
    {
        $application = $this->application();
        $this->fakeEngine();
        Queue::fake();

        (new InstallWordPressJob($application->id))->failed(new MaxAttemptsExceededException('InstallWordPressJob has been attempted too many times.'));

        Queue::assertNothingPushed();
        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true, InstallWordPressJob::GENERIC_FAILURE);
    }
}
