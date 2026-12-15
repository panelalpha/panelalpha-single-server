<?php

namespace Tests\Feature\ClientArea\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\WordPressSiteCreated;
use PanelAlpha\ClientArea\Hosting\DocumentRootResolver;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use Tests\TestCase;

/**
 * An install whose project the Engine removed while it ran ends failed, not
 * finished, so no "installed successfully" mail goes out for a site that no
 * longer exists (the steps after WordPress itself are best effort).
 */
final class InstallWordPressProjectGoneTest extends TestCase
{
    use JobFixtures, RefreshDatabase;

    private bool $projectGone = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
    }

    public function test_a_project_the_engine_no_longer_has_after_the_install_steps_fails_the_install(): void
    {
        $application = $this->application();
        $this->projectGone = true;
        $this->fakeEngine();

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FAILED, $this->install($application)->status);
        $this->assertNotified(InstallWordPressJob::FAILED_TYPE, true);
        Event::assertNotDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FINISHED_TYPE);
        Event::assertNotDispatched(WordPressSiteCreated::class);
    }

    public function test_a_project_the_engine_still_has_finishes_the_install(): void
    {
        $application = $this->application();
        $this->fakeEngine();

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FINISHED, $this->install($application)->status);
        $this->assertNotified(InstallWordPressJob::FINISHED_TYPE, false);
        Event::assertDispatched(WordPressSiteCreated::class);
    }

    private function application(): Application
    {
        $application = $this->bareApplication();
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::IN_PROGRESS,
            'params' => [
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
     * The Engine of a classic project `site1` that answers the whole install
     * chain. With `$projectGone` the project itself is no longer there.
     */
    private function fakeEngine(): void
    {
        $this->configureEngine();
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($request->method() === 'GET' && $path === '/api/projects/site1') {
                return $this->projectGone
                    // Engine: core/app/Http/Controllers/UserController.php:1310 -> UserController::show
                    ? Http::response(['message' => 'Project not found'], 404)
                    // Engine: core/app/Http/Controllers/UserController.php:1310 -> UserController::show
                    : Http::response(['data' => $this->engineProject(10, 'site1')]);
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
}
