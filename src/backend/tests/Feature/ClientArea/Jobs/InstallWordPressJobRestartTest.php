<?php

namespace Tests\Feature\ClientArea\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use Tests\TestCase;

/**
 * A panel restart stops the install workers mid-job; the entrypoint hands the
 * reserved rows back (`queue:release-reserved`) and the next worker runs the
 * install again. An exception still fails it once, with one notification.
 */
final class InstallWordPressJobRestartTest extends TestCase
{
    use JobFixtures, RefreshDatabase;

    /** @var list<string> Engine calls by "METHOD /path" */
    private array $calls = [];

    /** @var list<string> the database and user the site's wp-config.php names */
    private array $configNames = [];

    private bool $refusesEveryDrop = false;

    private bool $coreInstallFails = false;

    /** How many core installs the Engine drops without an answer, as its restart does. */
    private int $coreInstallDrops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
    }

    private function fakeEngine(): void
    {
        $this->configureEngine();
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $this->calls[] = $request->method().' '.$path;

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
            if ($request->method() === 'POST' && str_ends_with($path, '/wp/config')) {
                $this->configNames = [(string) $request['dbname'], (string) $request['dbuser']];

                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:126 -> store
                return Http::response(['data' => ['message' => 'Success.']]);
            }
            if ($request->method() === 'DELETE' && ($this->refusesEveryDrop || in_array(rawurldecode(basename($path)), $this->configNames, true))) {
                // Engine: core/app/Http/Controllers/User/Mysql/UserController.php:155 -> destroy, refused while wp-config.php names it (DatabaseController.php:218 alike)
                return Http::response(['message' => 'The MySQL user is the one the project\'s WordPress connects as and cannot be deleted while the site uses it.', 'errors' => ['user' => ['The MySQL user is the one the project\'s WordPress connects as and cannot be deleted while the site uses it.']]], 422);
            }
            if ($this->coreInstallDrops > 0 && str_ends_with($path, '/wp/core/install')) {
                $this->coreInstallDrops--;

                // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:241 -> install (the Engine restarted: the connection is dropped without an answer)
                throw new ConnectionException('cURL error 52: Empty reply from server');
            }
            if ($this->coreInstallFails && str_ends_with($path, '/wp/core/install')) {
                // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:241 -> install, WP-CLI failed
                return Http::response(['message' => 'Error: The site you have requested is not installed.', 'errors' => ['install' => ['Error: The site you have requested is not installed.']]], 422);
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
    private function application(array $params = []): Application
    {
        $application = $this->bareApplication(['status' => 'pending']);
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::IN_PROGRESS,
            'params' => $params + [
                'url' => 'https://site1.example.com',
                'title' => 'My blog',
                'admin_user' => 'admin',
                'admin_email' => 'owner@example.com',
                'admin_password' => 'Secret-pass-1',
                'dir' => '',
                'db_prefix' => 'wp_',
            ],
        ]);

        return $application;
    }

    private function install(Application $application): WordPressInstall
    {
        return WordPressInstall::query()->where('application_id', $application->id)->sole();
    }

    /** A worker took the job, then the container stopped under it. */
    private function cutOffByARestart(): void
    {
        $taken = Queue::connection(InstallWordPressJob::CONNECTION)->pop(InstallWordPressJob::INSTALLS_QUEUE);
        $this->assertNotNull($taken);
    }

    /** The next start: the entrypoint step, then one job on an install worker as supervisord runs it. */
    private function restartAndWork(): void
    {
        $this->artisan('queue:release-reserved')->assertSuccessful();
        $this->artisan('queue:work', [
            'connection' => InstallWordPressJob::CONNECTION,
            '--queue' => InstallWordPressJob::INSTALLS_QUEUE,
            '--once' => true,
            '--tries' => 1,
        ]);
    }

    /** One run on an install worker, a minute later: past the wait of a job queued again. */
    private function workAfterTheRetryDelay(): void
    {
        $this->travel(60)->seconds();
        $this->artisan('queue:work', [
            'connection' => InstallWordPressJob::CONNECTION,
            '--queue' => InstallWordPressJob::INSTALLS_QUEUE,
            '--once' => true,
        ]);
    }

    /**
     * @return list<string>
     */
    private function callsMatching(string $pattern): array
    {
        return array_values(array_filter($this->calls, static fn (string $call): bool => preg_match($pattern, $call) === 1));
    }

    private function notifications(string $type): int
    {
        return Event::dispatched(ClientAreaNotificationRequested::class, static fn (ClientAreaNotificationRequested $event): bool => $event->type === $type)->count();
    }

    private function installJobsLeft(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%InstallWordPressJob%')->count();
    }

    public function test_an_install_cut_off_by_a_restart_runs_again_and_finishes(): void
    {
        $application = $this->application();
        $this->fakeEngine();
        InstallWordPressJob::dispatch($application->id);

        $this->cutOffByARestart();
        $this->restartAndWork();

        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
        $this->assertCount(1, $this->callsMatching('#^POST /api/projects/site1/wp/core/install$#'));
        $this->assertSame(1, $this->notifications(InstallWordPressJob::FINISHED_TYPE));
        $this->assertSame(0, $this->notifications(InstallWordPressJob::FAILED_TYPE));
        $this->assertSame(0, $this->installJobsLeft());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_run_after_a_cut_off_drops_the_database_and_user_the_cut_off_run_created(): void
    {
        $application = $this->application([InstallWordPressJob::CREATED => ['database' => 'site1_wpold111', 'user' => 'site1_wpold111']]);
        $this->fakeEngine();
        InstallWordPressJob::dispatch($application->id);

        $this->cutOffByARestart();
        $this->restartAndWork();

        $this->assertCount(1, $this->callsMatching('#^DELETE /api/projects/site1/mysql/users/site1_wpold111$#'));
        $this->assertCount(1, $this->callsMatching('#^DELETE /api/projects/site1/mysql/databases/site1_wpold111$#'));
        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FINISHED, $install->status);
        $this->assertArrayNotHasKey(InstallWordPressJob::CREATED, $install->params);
        $this->assertArrayNotHasKey('admin_password', $install->params);
    }

    public function test_a_run_after_a_cut_off_past_wp_config_drops_that_runs_pair_once_its_own_config_is_in(): void
    {
        $application = $this->application([InstallWordPressJob::CREATED => ['database' => 'site1_wpold111', 'user' => 'site1_wpold111']]);
        $this->configNames = ['site1_wpold111', 'site1_wpold111'];
        $this->fakeEngine();
        InstallWordPressJob::dispatch($application->id);

        $this->cutOffByARestart();
        $this->restartAndWork();

        $config = array_search('POST /api/projects/site1/wp/config', $this->calls, true);
        $dropUser = array_search('DELETE /api/projects/site1/mysql/users/site1_wpold111', $this->calls, true);
        $dropDatabase = array_search('DELETE /api/projects/site1/mysql/databases/site1_wpold111', $this->calls, true);
        $this->assertIsInt($config);
        $this->assertIsInt($dropUser);
        $this->assertIsInt($dropDatabase);
        $this->assertGreaterThan($config, $dropUser, 'the old user goes after wp-config.php names the new one');
        $this->assertGreaterThan($config, $dropDatabase, 'the old database goes after wp-config.php names the new one');
        $this->assertCount(1, $this->callsMatching('#^POST /api/projects/site1/mysql/databases$#'));
        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FINISHED, $install->status);
        $this->assertArrayNotHasKey(InstallWordPressJob::CREATED, $install->params);
        $this->assertArrayNotHasKey(InstallWordPressJob::TO_DROP, $install->params);
    }

    public function test_a_drop_the_engine_refuses_stays_recorded_on_the_install(): void
    {
        $application = $this->application([InstallWordPressJob::CREATED => ['database' => 'site1_wpold111', 'user' => 'site1_wpold111']]);
        $this->refusesEveryDrop = true;
        $this->fakeEngine();
        Log::spy();
        InstallWordPressJob::dispatch($application->id);

        $this->cutOffByARestart();
        $this->restartAndWork();

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FINISHED, $install->status);
        $this->assertSame([['database' => 'site1_wpold111', 'user' => 'site1_wpold111']], $install->params[InstallWordPressJob::TO_DROP] ?? null);
        $this->assertArrayNotHasKey(InstallWordPressJob::CREATED, $install->params);
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'did not drop')
            && ($context['user'] ?? $context['database'] ?? null) === 'site1_wpold111');
    }

    public function test_a_failed_run_keeps_the_pair_its_wp_config_names_and_the_retry_drops_it(): void
    {
        $application = $this->application();
        $this->coreInstallFails = true;
        $this->fakeEngine();
        InstallWordPressJob::dispatch($application->id);
        $this->restartAndWork();

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FAILED, $install->status);
        [$database, $user] = $this->configNames;
        $this->assertSame([['database' => $database, 'user' => $user]], $install->params[InstallWordPressJob::TO_DROP] ?? null);

        $this->coreInstallFails = false;
        $install->update(['status' => WordPressInstall::IN_PROGRESS, 'error' => null]);
        InstallWordPressJob::dispatch($application->id);
        $this->restartAndWork();

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FINISHED, $install->status);
        $this->assertNotSame([$database, $user], $this->configNames);
        $secondConfig = array_keys($this->calls, 'POST /api/projects/site1/wp/config', true)[1] ?? null;
        $databaseDrops = array_keys($this->calls, 'DELETE /api/projects/site1/mysql/databases/'.$database, true);
        $userDrops = array_keys($this->calls, 'DELETE /api/projects/site1/mysql/users/'.$user, true);
        $this->assertIsInt($secondConfig);
        $this->assertGreaterThan($secondConfig, max($databaseDrops));
        $this->assertGreaterThan($secondConfig, max($userDrops));
        $this->assertArrayNotHasKey(InstallWordPressJob::TO_DROP, $install->params);
    }

    public function test_a_run_cut_off_after_wordpress_was_installed_only_finishes_the_steps_after_it(): void
    {
        $application = $this->application();
        $this->fakeEngine();
        InstallWordPressJob::dispatch($application->id);

        $this->cutOffByARestart();
        $this->install($application)->update(['status' => WordPressInstall::FINISHED]);
        $this->restartAndWork();

        $this->assertSame([], $this->callsMatching('#^(POST|PUT|DELETE) #'), 'WordPress is not installed again');
        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
        $this->assertSame(Application::TYPE_WORDPRESS, $application->refresh()->type);
        $this->assertSame(1, $this->notifications(InstallWordPressJob::FINISHED_TYPE));
    }

    public function test_an_exception_fails_the_install_on_its_first_run_with_one_notification(): void
    {
        $application = $this->application();
        $this->fakeEngine();
        $this->app->bind(ServerTypes::class, static fn () => throw new \RuntimeException('Unexpected failure.'));
        InstallWordPressJob::dispatch($application->id);

        $this->artisan('queue:work', [
            'connection' => InstallWordPressJob::CONNECTION,
            '--queue' => InstallWordPressJob::INSTALLS_QUEUE,
            '--once' => true,
            '--tries' => 1,
        ]);

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FAILED, $install->status);
        $this->assertSame(InstallWordPressJob::GENERIC_FAILURE, $install->error);
        $this->assertSame(1, $this->notifications(InstallWordPressJob::FAILED_TYPE));
        $this->assertSame(0, $this->installJobsLeft(), 'not handed back for another try');
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_an_engine_restart_during_the_install_runs_it_again_without_a_failure_notice(): void
    {
        $application = $this->application();
        $this->coreInstallDrops = 1;
        $this->fakeEngine();
        InstallWordPressJob::dispatch($application->id);

        $this->workAfterTheRetryDelay();

        $this->assertSame(WordPressInstall::IN_PROGRESS, $this->install($application)->status);
        $this->assertSame(0, $this->notifications(InstallWordPressJob::FAILED_TYPE));
        $this->assertSame(1, $this->installJobsLeft(), 'queued again');
        [$firstDatabase, $firstUser] = $this->configNames;

        $this->workAfterTheRetryDelay();

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FINISHED, $install->status);
        $this->assertSame(1, $this->notifications(InstallWordPressJob::FINISHED_TYPE));
        $this->assertSame(0, $this->notifications(InstallWordPressJob::FAILED_TYPE));
        $this->assertCount(1, $this->callsMatching('#^DELETE /api/projects/site1/mysql/databases/'.$firstDatabase.'$#'), 'the first run\'s database goes');
        $this->assertCount(1, $this->callsMatching('#^DELETE /api/projects/site1/mysql/users/'.$firstUser.'$#'), 'the first run\'s user goes');
        $this->assertArrayNotHasKey(InstallWordPressJob::TO_DROP, $install->params);
        $this->assertSame(0, $this->installJobsLeft());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_an_engine_that_keeps_dropping_the_install_fails_it_once_on_the_last_try(): void
    {
        $application = $this->application();
        $this->coreInstallDrops = 3;
        $this->fakeEngine();
        InstallWordPressJob::dispatch($application->id);

        $this->workAfterTheRetryDelay();
        $this->workAfterTheRetryDelay();
        $this->workAfterTheRetryDelay();

        $install = $this->install($application);
        $this->assertSame(WordPressInstall::FAILED, $install->status);
        $this->assertSame(1, $this->notifications(InstallWordPressJob::FAILED_TYPE));
        $this->assertSame(0, $this->notifications(InstallWordPressJob::FINISHED_TYPE));
        $this->assertSame(0, $this->installJobsLeft());
    }

    public function test_a_timed_out_install_is_not_tried_again(): void
    {
        $job = new InstallWordPressJob(1);

        $this->assertTrue($job->failOnTimeout);
        $this->assertSame(1, $job->maxExceptions);
        $this->assertLessThan((int) config('queue.connections.'.InstallWordPressJob::CONNECTION.'.retry_after'), $job->timeout);
    }
}
