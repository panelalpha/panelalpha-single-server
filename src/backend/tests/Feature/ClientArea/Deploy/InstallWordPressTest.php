<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\WordPressSiteCreated;
use PanelAlpha\ClientArea\Hosting\DocumentRootResolver;
use PanelAlpha\ClientArea\Http\Requests\Project\InstallWordPressRequest;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Onboarding\WordPressVersionPhpGuard;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PanelAlpha\ClientArea\Projects\RunState;
use PanelAlpha\ClientArea\Projects\WordPressInstallService;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Install WordPress on classic hosting (Engine 2.2.0).
 *
 * Contract:
 * - CA: the domain step `POST /services/{id}/domains {domain}`
 *   (`OnboardingModalWrapper.vue:1561-1576`) creates the classic project and
 *   answers `{data:{id, domain}}`; then `POST /instances/install` (rewritten to
 *   `/projects/install`) with `{service_id, domain_id, install_method, name,
 *   theme, shared_access, …standard form}` (`OnboardingModalWrapper.vue:1605-1614`,
 *   `OnboardingStandardFormModal.vue:713-730`); it reads `response.data.data`
 *   (`:1616-1621`) and waits for `user.instance.installation_finished|failed`
 *   (`apis/Auth.js:373-381`). Retry: `PUT /instances/{id}/retry-install`
 *   (`:1643-1654`).
 * - Old: `InstanceController::install` (:297-492) answered 201 `InstanceResource`
 *   with `async_status.installation: in_progress` and queued `InstallInstance`
 *   (`InstanceInstallRequest` rules, defaults https, `admin`, the user's email,
 *   a generated password); privilege `service.create_instance`, activity
 *   `user.instance.install`.
 * - Engine (develop-2-2-0): `POST wp/core/download` (`WpCoreController::download`
 *   :187, 409 when core files exist), `POST mysql/databases` (`DatabaseController::store`
 *   :117, `{data:{database}}`), `POST mysql/users` (`UserController::store` :105,
 *   `{data:{user}}`), `PUT mysql/privileges/{u}/{db}` (`PrivilegesController::update`
 *   :86, `{success:true}`), `GET mysql/server-info` (`MysqlController::serverInfo` :38),
 *   `POST wp/config` (`WpConfigController::store` :126), `POST wp/core/install`
 *   (`WpCoreController::install` :241), `PUT wp/language` (`WpLanguageController::update`
 *   :59), `GET tasks` (`TaskController::index` :91).
 */
final class InstallWordPressTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** @var list<string> Engine calls by "METHOD /path" */
    private array $calls = [];

    /** The project's row status when the install's sync listed the Engine's projects (`$taskAfterInstall` runs). */
    private ?string $statusAtSync = null;

    /** @var list<array{?string, ?string}> the row status and the install status at each read of the WordPress core */
    private array $atCoreRead = [];

    /**
     * The Engine of a classic project `site1` that answers the whole install
     * chain; `$fail` makes one step answer `[status, body]`, `$activeTasks` is
     * how many polls still see a running task.
     *
     * @param  array<string, array{int, array<string, mixed>}>  $fail  "METHOD path-suffix" => [status, body]
     * @param  list<array<string, mixed>>  $offers  what the WordPress.org version check offers (empty: the call never answers)
     * @param  string|null  $php  the main domain's PHP version (null: the Engine tells none)
     */
    private function fakeEngine(array $fail = [], int $activeTasks = 0, array $offers = [], bool $taskAfterInstall = false, ?string $php = null): void
    {
        $this->configureEngine();
        $installed = false;
        Http::fake([
            // External: https://codex.wordpress.org/WordPress.org_API (api.wordpress.org/core/version-check/1.7/; the panel's version list)
            'api.wordpress.org/*' => Http::response(['offers' => $offers]),
            // Engine: core/app/Http/Controllers/DomainController.php:49 -> getPhpVersion (`{data: "8.4"|null}`)
            'engine.example.com/api/domains/*/php-version' => Http::response(['data' => $php]),
            '*' => function (Request $request) use ($fail, &$activeTasks, $taskAfterInstall, &$installed) {
                $path = (string) parse_url($request->url(), PHP_URL_PATH);
                $key = $request->method().' '.$path;
                $this->calls[] = $key;
                foreach ($fail as $suffix => [$status, $body]) {
                    [$method, $tail] = explode(' ', $suffix, 2);
                    if ($method === $request->method() && str_ends_with($path, $tail)) {
                        // Engine: core/app/Http/Controllers/User/Wp/WordPressController.php:23-40 -> respond (the failing step's refusal)
                        return Http::response($body, $status);
                    }
                }

                if (str_ends_with($path, '/wp/core/install')) {
                    $installed = true;
                }
                if ($path === '/api/tasks') {
                    // `$taskAfterInstall`: a task of the project the Engine runs after the install (a follow-up, or another queued job).
                    $running = $activeTasks-- > 0 || ($taskAfterInstall && $installed);

                    // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (status=active, the project's create task)
                    return Http::response(['data' => $running ? [['id' => 41, 'status' => 'running', 'username' => 'site1']] : [], 'meta' => ['last_page' => 1, 'total' => $running ? 1 : 0]]);
                }
                if ($request->method() === 'GET' && str_ends_with($path, '/wp/core')) {
                    $row = Application::query()->where('engine_username', 'site1')->first();
                    $this->atCoreRead[] = [$row?->status, $row?->wordpressInstall()->value('status')];

                    // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:85 -> status (`state`, `version`)
                    return Http::response(['data' => $installed ? ['installed' => true, 'state' => 'installed', 'version' => '6.8.1'] : ['installed' => false, 'state' => 'not_installed', 'version' => null]]);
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
                if (str_ends_with($path, '/wp/language')) {
                    // Engine: core/app/Http/Controllers/User/Wp/WpLanguageController.php:59-64 -> update
                    return Http::response(['data' => ['language' => $request['language'], 'message' => 'Language activated.']]);
                }
                if (str_contains($path, '/projects/all')) {
                    if ($taskAfterInstall && $installed) {
                        $this->statusAtSync = Application::query()->where('engine_username', 'site1')->value('status');
                    }
                    // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
                    return Http::response(['data' => [$this->engineProject(10, 'site1')]]);
                }
                if (str_ends_with($path, '/domains')) {
                    // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list (the main domain's document root)
                    return Http::response(['data' => [['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['document_root' => '/site1.example.com/public_html']]]]);
                }

                // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:126 -> store; WpCoreController.php:241 -> install; WpThemeController.php:292/339 (`{data:{message}}`)
                return Http::response(['data' => ['message' => 'Success.']]);
            },
        ]);
    }

    /** The classic project the domain step created, which the install may target. */
    private function application(User $user): Application
    {
        $application = $this->domainStepProject($user);
        $this->calls = [];

        return $application;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function startInstall(Application $application, array $params = []): void
    {
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::IN_PROGRESS,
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
    }

    private function runJob(Application $application): void
    {
        (new InstallWordPressJob($application->id))->handle(app(ApplicationSynchronizer::class), app(DocumentRootResolver::class));
    }

    /**
     * The chain end to end: the CA's domain step creates the classic project,
     * the install answers the old 201 with `installation: in_progress` and
     * queues the job, and the job installs WordPress through the Engine.
     */
    public function test_the_domain_step_then_install_runs_the_whole_chain(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll; :300 -> projects storeAsync
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'shop', 'details' => ['username' => 'shop', 'domain' => 'shop.example.com']]], 202),
        ]);
        $user = User::factory()->create(['email' => 'owner@example.com']);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        $domainId = $this->actingAs($user)->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => 'shop.example.com'])
            ->assertStatus(202)->json('data.id');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:713-730)
        $response = $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $domainId,
            'install_method' => 'advanced',
            'install_type' => 'clean',
            'name' => 'My shop',
            'protocol' => 'https://',
            'dir' => '',
            'language' => 'pl_PL',
            'version' => 'latest',
            'admin_username' => 'boss',
            'admin_password' => 'Secret-pass-1',
            'admin_email' => 'boss@example.com',
            'db_prefix' => 'wp_',
            'theme' => 'astra',
            'shared_access' => [],
        ]);

        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
        $response->assertCreated()->assertJsonPath('data.id', $domainId)->assertJsonPath('data.async_status.installation', 'in_progress');
        Queue::assertPushed(InstallWordPressJob::class, fn (InstallWordPressJob $job): bool => $job->applicationId === $domainId);

        $application = Application::query()->findOrFail($domainId);
        $install = $application->wordpressInstall;
        $this->assertNotNull($install);
        $this->assertSame('https://shop.example.com', $install->params['url']);
        $this->assertSame('pl_PL', $install->params['locale']);
        $this->assertNull($install->params['version']);
        $this->assertSame('My shop', $application->site_name);
        // The admin password is encrypted at rest.
        $this->assertStringNotContainsString('Secret-pass-1', (string) DB::table('wordpress_installs')->value('params'));

        $this->assertSame([
            'user_id' => $user->id,
            'action' => 'user.instance.install',
        ], (array) DB::table('activity_logs')->select('user_id', 'action')->latest('id')->first());
    }

    /**
     * Community's onboarding is always the simple one, where
     * the old code forced a clean install whatever `install_type` said
     * (`generateSuperQuickInstallParams()`, packages/api/app/Http/Requests/User/
     * InstanceInstallRequest.php:118-127), so a clone request still starts the
     * clean install. Community gives no template, so a template request is
     * refused rather than answered with a site the client did not ask for; the
     * paid product's advanced mode refuses both
     * (packages/edition-pro/tests/ClientArea/OnboardingCatalogTest).
     */
    public function test_community_ignores_the_clone_type_and_refuses_the_template_type(): void
    {
        Queue::fake();
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => [$this->engineProject(10, 'site1'), $this->engineProject(11, 'site2')]]),
        ]);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        // Both are classic projects the domain step created (the install's only targets).
        Application::query()->update(['onboarding_at' => now()]);

        $body = ['service_id' => VirtualService::ID, 'install_method' => 'advanced', 'clone_instance_id' => 1, 'instance_template_id' => 2, 'shared_access' => []];
        $clone = (int) Application::query()->where('engine_username', 'site1')->value('id');
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:713-730)
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
        $this->actingAs($user)->postJson('/api/projects/install', $body + ['domain_id' => $clone, 'install_type' => 'clone'])
            ->assertCreated()->assertJsonPath('data.id', $clone);

        $template = (int) Application::query()->where('engine_username', 'site2')->value('id');
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:713-730)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the error alert)
        $this->actingAs($user)->postJson('/api/projects/install', $body + ['domain_id' => $template, 'install_type' => 'template'])
            ->assertStatus(422)->assertJsonPath('errors.instance_template_id', [__('client-area::general.template_not_offered')]);
        Queue::assertPushed(InstallWordPressJob::class, 1);
    }

    /**
     * Community has no plan and no shared access, so the install keeps the sent site name (else the
     * domain), ignores a typed `db_name` (its form never offers the field; the job generates the name) and
     * `shared_access`, and allows the WordPress type. The paid answers are the plan's
     * (packages/edition-pro/tests/ClientArea/PlanOnboardingTest).
     */
    public function test_community_keeps_the_name_generates_the_database_and_shares_nothing(): void
    {
        Queue::fake();
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => [$this->engineProject(10, 'site1'), $this->engineProject(11, 'site2')]]),
        ]);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $site1 = Application::query()->where('engine_username', 'site1')->firstOrFail();
        $site2 = Application::query()->where('engine_username', 'site2')->firstOrFail();
        // Both are classic projects the domain step created (the install's only targets).
        Application::query()->whereKey([$site1->id, $site2->id])->update(['onboarding_at' => now()]);

        foreach ([[$site1, 'Mine'], [$site2, null]] as [$application, $name]) {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:496-505)
            // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
            $this->actingAs($user)->postJson('/api/projects/install', [
                'service_id' => VirtualService::ID, 'domain_id' => $application->id, 'install_method' => 'simple',
                'name' => $name, 'db_name' => '1 not a name', 'shared_access' => ['friend@example.com'],
            ])->assertCreated()->assertJsonPath('data.id', $application->id);
        }

        $this->assertSame('Mine', $site1->refresh()->site_name);
        $this->assertSame('site2.example.com', $site2->refresh()->site_name);
        $this->assertNull($site1->wordpressInstall?->params['db_name']);
        $this->assertNull($site2->wordpressInstall?->params['db_name']);
        $this->assertSame(1, User::query()->count());
        Queue::assertPushed(InstallWordPressJob::class, 2);
    }

    /**
     * `name` is the site's title: `wp_install` is an account tool, its project is `domain_id`.
     */
    public function test_wp_install_over_mcp_keeps_the_site_title(): void
    {
        Queue::fake();
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => [$this->engineProject(10, 'site1')]]),
        ]);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        $site1 = Application::query()->where('engine_username', 'site1')->firstOrFail();
        $site1->forceFill(['onboarding_at' => now()])->save();
        config(['sanctum.stateful' => []]);
        $this->app['auth']->forgetGuards();
        $key = (string) app(UserApiTokens::class)->create($user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'wp_install', 'arguments' => [
            'service_id' => VirtualService::ID, 'domain_id' => $site1->id, 'install_type' => 'clean', 'name' => 'ZZ Top Title',
        ]]], ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream'])->assertOk();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $this->assertStringNotContainsString('"isError":true', $body);

        $this->assertSame('ZZ Top Title', $site1->refresh()->site_name);
        $this->assertSame('ZZ Top Title', $site1->wordpressInstall?->params['title']);
        Queue::assertPushed(InstallWordPressJob::class, 1);
    }

    /**
     * The server stops answering right after the domain step. The Engine's breaker knows the server is down, so the
     * run ends at once without an installation step and the install is queued again a minute later.
     */
    public function test_a_server_that_stops_answering_queues_the_install_again(): void
    {
        Sleep::fake(syncWithCarbon: true);
        Event::fake([ClientAreaNotificationRequested::class]);
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/TaskController.php:91 -> index. The server stops answering: the call
        // never connects (cURL 7), which is what opens the Engine's breaker.
        Http::fake([
            'engine.example.com/api/tasks*' => static fn ($request) => throw new ConnectException(
                'cURL error 7: Failed to connect',
                $request->toPsrRequest(),
                null,
                ['errno' => 7, 'connect_time' => 0],
            ),
            '*' => Http::response(['data' => []]),
        ]);
        $this->startInstall($application);

        $this->runJob($application);

        $install = $application->fresh()?->wordpressInstall;
        $this->assertSame(WordPressInstall::IN_PROGRESS, $install?->status);
        $this->assertNull($install?->error);
        Queue::assertPushed(InstallWordPressJob::class, fn (InstallWordPressJob $job): bool => $job->delay === InstallWordPressJob::SERVER_RETRY_DELAYS[0]);
        Event::assertNotDispatched(ClientAreaNotificationRequested::class);
        $this->assertSame([], array_values(array_filter($this->calls, fn (string $c): bool => $c !== 'GET /api/tasks' && ! str_contains($c, '/projects/all'))), implode(', ', $this->calls));
        Carbon::setTestNow();
    }

    /**
     * The runs queued again found the server down as well: the install fails with that reason and runs no
     * installation step.
     */
    public function test_a_server_that_stops_answering_fails_the_install_with_its_reason(): void
    {
        Sleep::fake(syncWithCarbon: true);
        Event::fake([ClientAreaNotificationRequested::class]);
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/TaskController.php:91 -> index. The server stops answering: the call
        // never connects (cURL 7), which is what opens the Engine's breaker.
        Http::fake([
            'engine.example.com/api/tasks*' => static fn ($request) => throw new ConnectException(
                'cURL error 7: Failed to connect',
                $request->toPsrRequest(),
                null,
                ['errno' => 7, 'connect_time' => 0],
            ),
            '*' => Http::response(['data' => []]),
        ]);
        $this->startInstall($application, [InstallWordPressJob::SERVER_RETRIES => count(InstallWordPressJob::SERVER_RETRY_DELAYS)]);

        $this->runJob($application);

        Queue::assertNothingPushed();
        $install = $application->fresh()?->wordpressInstall;
        $this->assertSame(WordPressInstall::FAILED, $install?->status);
        $this->assertSame(InstallWordPressJob::SERVER_NOT_ANSWERING, $install?->error);
        $this->assertSame([], array_values(array_filter($this->calls, fn (string $c): bool => $c !== 'GET /api/tasks' && ! str_contains($c, '/projects/all'))), implode(', ', $this->calls));
        Carbon::setTestNow();
    }

    /**
     * `wp-login.php` checks the password with the slashes WordPress adds to
     * every POSTed value, while WP-CLI stores what it is given, so a quote
     * or backslash reaches `wp core install` slashed and the browser sign-in matches.
     */
    public function test_a_password_with_quotes_is_installed_as_the_sign_in_checks_it(): void
    {
        Queue::fake();
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $this->fakeEngine();
        $application = $this->application($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
            'admin_password' => 'Ab"cd\'ef\\g9',
        ])->assertCreated();
        $this->runJob($application);

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/wp/core/install')
            && $r['admin_password'] === 'Ab\\"cd\\\'ef\\\\g9');
    }

    public function test_the_job_runs_download_database_config_install_and_language(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $this->fakeEngine();
        $application = $this->application($user);
        $this->startInstall($application, ['locale' => 'pl_PL', 'version' => '6.8.1', 'theme' => 'astra']);

        $this->runJob($application);

        $chain = array_values(array_filter($this->calls, fn (string $call): bool => ! str_contains($call, '/projects/all')));
        $this->assertSame('GET /api/tasks', $chain[0]);
        $this->assertSame('GET /api/projects/site1', $chain[1], 'whether its create ended well');
        $this->assertSame('POST /api/projects/site1/wp/core/download', $chain[2]);
        $this->assertSame('POST /api/projects/site1/mysql/databases', $chain[3]);
        $this->assertSame('POST /api/projects/site1/mysql/users', $chain[4]);
        $this->assertStringStartsWith('PUT /api/projects/site1/mysql/privileges/site1_wp', $chain[5]);
        $this->assertSame('GET /api/projects/site1/mysql/server-info', $chain[6]);
        $this->assertSame('POST /api/projects/site1/wp/config', $chain[7]);
        $this->assertSame('POST /api/projects/site1/wp/core/install', $chain[8]);
        $this->assertSame('PUT /api/projects/site1/wp/language', $chain[9]);
        $this->assertSame('POST /api/projects/site1/wp/themes/install', $chain[10]);
        $this->assertSame('POST /api/projects/site1/wp/themes/astra/activate', $chain[11]);

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/wp/core/download') && $r->data() === ['locale' => 'pl_PL', 'version' => '6.8.1']);
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/mysql/privileges/') && $r['privileges'] === 'ALL PRIVILEGES');
        Http::assertSent(function (Request $r): bool {
            if (! str_ends_with($r->url(), '/wp/config')) {
                return false;
            }
            $data = $r->data();

            return str_starts_with((string) $data['dbname'], 'site1_wp') && $data['dbname'] === $data['dbuser']
                && strlen((string) $data['dbpass']) === 24 && $data['dbhost'] === 'database-users.shared-hosting.palocal'
                && $data['dbprefix'] === 'wp_' && $data['locale'] === 'pl_PL' && $data['force'] === true;
        });
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/wp/core/install') && $r->data() === [
            'url' => 'https://site1.example.com', 'title' => 'My blog', 'admin_user' => 'admin',
            'admin_email' => 'owner@example.com', 'admin_password' => 'Secret-pass-1', 'skip_email' => true,
        ]);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/wp/language') && $r->data() === ['language' => 'pl_PL']);

        $install = $application->fresh()?->wordpressInstall;
        $this->assertSame(WordPressInstall::FINISHED, $install?->status);
        $this->assertArrayNotHasKey('admin_password', $install->params);
        $this->assertSame(Application::TYPE_WORDPRESS, $application->fresh()?->type);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn ($e): bool => $e->type === 'user.instance.installation_finished' && $e->includeInstance);
        // The new site is announced for the paid edition's plan steps.
        Event::assertDispatched(WordPressSiteCreated::class, fn (WordPressSiteCreated $e): bool => $e->application->is($application) && $e->origin === WordPressSiteCreated::INSTALL);
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'DELETE');
    }

    /**
     * The install's sync keeps a panel-created row `pending` while the Engine lists
     * any task of the project; once the install has finished the account is up, so the row takes the Engine's status at once.
     */
    public function test_a_finished_install_leaves_pending_even_while_the_engine_still_runs_a_task_of_the_project(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $this->fakeEngine(taskAfterInstall: true);
        $application = $this->application($user);
        // The domain step's new row: `pending` until the panel sees the create through.
        $application->forceFill(['status' => 'pending'])->save();
        $this->startInstall($application);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FINISHED, $application->fresh()?->wordpressInstall?->status);
        // Already when the job's own sync lists the projects (its Engine calls take seconds): the row left `pending` with the
        // install's `finished`, so the follow-up task does not hold it and the sync does not ask about it.
        $this->assertSame('active', $this->statusAtSync);
        $this->assertSame('active', $application->fresh()?->status);
        $this->assertSame(1, count(array_filter($this->calls, fn (string $c): bool => $c === 'GET /api/tasks')), implode(', ', $this->calls));
    }

    /**
     * The project leaves `pending` with its WordPress version already known,
     * never `active` with `version: null` while the version is still read; the
     * project list carries the version the panel read.
     */
    public function test_the_project_leaves_pending_with_its_wordpress_version_known(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $this->fakeEngine();
        $application = $this->application($user);
        $application->forceFill(['status' => 'pending'])->save();
        $this->startInstall($application);

        $this->runJob($application);

        $this->assertNotSame([], $this->atCoreRead);
        $this->assertSame(['pending', WordPressInstall::IN_PROGRESS], end($this->atCoreRead));
        $this->assertSame('active', $application->fresh()?->status);
        $this->assertSame('6.8.1', ProjectWordPressDetails::knownVersion($application));

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $listed = collect($this->actingAs($user)->getJson('/api/projects')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('6.8.1', $listed[$application->id]['version'] ?? null);
    }

    /**
     * An install posted once the domain step's account is up (a control
     * panel made it before the client chose WordPress, a fast Engine create):
     * the project reads `pending`, not `active`, until WordPress answers, and
     * a sync while the panel installs keeps it so although the Engine lists
     * the project active.
     */
    public function test_an_install_keeps_an_active_project_pending_until_wordpress_answers(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        $this->assertSame('active', $application->status);
        // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (status=active: none for the project)
        Http::fake(['engine.example.com/api/tasks*' => Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]])]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:713-730)
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'advanced',
            'install_type' => 'clean',
            'name' => 'My blog',
            'protocol' => 'https://',
            'dir' => '',
            'version' => 'latest',
            'admin_username' => 'admin',
            'admin_password' => 'Secret-pass-1',
            'admin_email' => 'owner@example.com',
            'db_prefix' => 'wp_',
            'shared_access' => [],
        ])
            ->assertCreated()
            // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.async_status.installation', 'in_progress');

        app(ApplicationSynchronizer::class)->sync((int) $application->engine_id);

        $this->assertSame('pending', $application->fresh()?->status);

        // Once the install ended, the Engine's status counts again.
        WordPressInstall::query()->where('application_id', $application->id)->update(['status' => WordPressInstall::FAILED]);
        app(ApplicationSynchronizer::class)->sync((int) $application->engine_id);

        $this->assertSame('active', $application->fresh()?->status);
    }

    /**
     * A failed install no longer holds the row `pending`: it takes the
     * Engine's status at once (here `active`, shown running with errors),
     * not with the next scheduled sync.
     */
    public function test_an_install_that_failed_takes_the_engine_status_at_once(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $this->fakeEngine(fail: ['POST /wp/core/install' => [422, ['message' => 'Installation failed.']]]);
        $application = $this->application($user);
        $application->forceFill(['status' => 'pending'])->save();
        $this->startInstall($application);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
        $this->assertSame('active', $application->fresh()?->status);
        $this->assertSame(RunState::RUNNING_WITH_ERRORS, RunState::displayStatus($application->fresh()));
    }

    /**
     * A listener that still sets the new site up (the paid edition's
     * onboarding solution; the old install job applied it before it told the
     * user) holds the job's `installation_finished` and sends it itself.
     */
    public function test_a_held_finished_notification_is_left_to_the_listener(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $seen = [];
        Event::listen(WordPressSiteCreated::class, function (WordPressSiteCreated $event) use (&$seen): void {
            $seen[] = $event->finishedNotification;
            $this->assertTrue($event->holdFinishedNotification());
        });
        $user = User::factory()->create();
        $this->fakeEngine();
        $application = $this->application($user);
        $this->startInstall($application);

        $this->runJob($application);

        $this->assertSame(['user.instance.installation_finished'], $seen);
        $this->assertSame(WordPressInstall::FINISHED, $application->fresh()?->wordpressInstall?->status);
        Event::assertNotDispatched(ClientAreaNotificationRequested::class);
    }

    /**
     * The description the user typed for the AI site builders (old
     * `InstanceInstallRequest` `site_description`, kept in
     * `install_details`) stays with the install for the paid edition.
     */
    public function test_the_site_description_is_kept_with_the_install(): void
    {
        Queue::fake();
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => [$this->engineProject(10, 'site1'), $this->engineProject(11, 'site2')]]),
        ]);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        Application::query()->update(['onboarding_at' => now()]);
        $site1 = Application::query()->where('engine_username', 'site1')->firstOrFail();
        $site2 = Application::query()->where('engine_username', 'site2')->firstOrFail();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:496-505)
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $site1->id, 'install_method' => 'simple', 'site_description' => 'A bakery in Gdansk',
        ])->assertCreated();
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:496-505)
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $site2->id, 'install_method' => 'simple',
        ])->assertCreated();

        $this->assertSame('A bakery in Gdansk', $site1->refresh()->wordpressInstall?->params['site_description']);
        $this->assertSame('', $site2->refresh()->wordpressInstall?->params['site_description']);
    }

    public function test_the_default_locale_sends_no_language_and_a_subdirectory_its_path(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $this->fakeEngine();
        $application = $this->application($user);
        $this->startInstall($application, ['dir' => 'blog', 'url' => 'https://site1.example.com/blog']);

        $this->runJob($application);

        $path = '/home/site1/site1.example.com/public_html/blog';
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/wp/core/download') && $r->data() === ['path' => $path]);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/wp/config') && $r['path'] === $path);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/wp/core/install') && $r['path'] === $path && $r['url'] === 'https://site1.example.com/blog');
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/wp/language'));
        $this->assertSame(WordPressInstall::FINISHED, $application->fresh()?->wordpressInstall?->status);
    }

    /**
     * @return array<string, array{string, int, bool}>
     */
    public static function failingSteps(): array
    {
        // [failing step, status, whether the database and user existed]
        return [
            'download' => ['POST /wp/core/download', 422, false],
            'database' => ['POST /mysql/databases', 422, false],
            'config' => ['POST /wp/config', 422, true],
            'core install' => ['POST /wp/core/install', 422, true],
            'core install 5xx' => ['POST /wp/core/install', 500, true],
        ];
    }

    #[DataProvider('failingSteps')]
    public function test_a_failed_step_drops_what_the_run_created_and_notifies(string $step, int $status, bool $rolledBack): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $this->fakeEngine([$step => [$status, ['message' => 'Error: the step failed.', 'errors' => ['wp' => ['Error: the step failed.']]]]]);
        $application = $this->application($user);
        $this->startInstall($application);

        $this->runJob($application);

        $deletes = array_values(array_filter($this->calls, fn (string $call): bool => str_starts_with($call, 'DELETE ')));
        if ($rolledBack) {
            $this->assertCount(2, $deletes);
            $this->assertStringStartsWith('DELETE /api/projects/site1/mysql/users/site1_wp', $deletes[0]);
            $this->assertStringStartsWith('DELETE /api/projects/site1/mysql/databases/site1_wp', $deletes[1]);
        } else {
            $this->assertSame([], $deletes);
        }

        $install = $application->fresh()?->wordpressInstall;
        $this->assertSame(WordPressInstall::FAILED, $install?->status);
        $this->assertNotNull($install->error);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn ($e): bool => $e->type === 'user.instance.installation_failed' && $e->isError && $e->includeInstance);
        Event::assertNotDispatched(WordPressSiteCreated::class);
    }

    public function test_a_retry_finds_its_earlier_download_and_carries_on(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $this->fakeEngine(['POST /wp/core/download' => [409, ['message' => 'WordPress core files already exist.']]]);
        $application = $this->application($user);
        $this->startInstall($application);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FINISHED, $application->fresh()?->wordpressInstall?->status);
    }

    public function test_the_job_waits_for_the_create_task_and_gives_up_after_the_budget(): void
    {
        Sleep::fake(syncWithCarbon: true);
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $this->fakeEngine([], activeTasks: 2);
        $application = $this->application($user);
        $this->startInstall($application);

        $this->runJob($application);

        $this->assertSame(3, count(array_filter($this->calls, fn (string $c): bool => $c === 'GET /api/tasks')));
        $this->assertSame(WordPressInstall::FINISHED, $application->fresh()?->wordpressInstall?->status);
        Http::assertSent(function (Request $r): bool {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return str_contains($r->url(), '/api/tasks') && ($query['username'] ?? null) === 'site1' && ($query['status'] ?? null) === 'active';
        });

        Carbon::setTestNow();
    }

    public function test_a_create_task_still_running_after_the_budget_fails_the_install(): void
    {
        Sleep::fake(syncWithCarbon: true);
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $this->fakeEngine([], activeTasks: 1000);
        $application = $this->application($user);
        $this->startInstall($application);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
        $this->assertSame(InstallWordPressJob::STILL_CREATING, $application->fresh()?->wordpressInstall?->error);
        $this->assertSame([], array_values(array_filter($this->calls, fn (string $c): bool => $c !== 'GET /api/tasks' && ! str_contains($c, '/projects/all'))), implode(', ', $this->calls));
        $this->assertSame(900, InstallWordPressJob::CREATE_WAIT_SECONDS);
        $this->assertSame(5, InstallWordPressJob::POLL_SECONDS);
        $this->assertSame(600, InstallWordPressJob::ENGINE_TIMEOUT_SECONDS);
        Carbon::setTestNow();
    }

    public function test_the_safety_net_marks_a_running_install_failed(): void
    {
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->startInstall($application);

        (new InstallWordPressJob($application->id))->failed(new \RuntimeException('worker died'));

        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
        $this->assertSame(InstallWordPressJob::GENERIC_FAILURE, $application->fresh()?->wordpressInstall?->error);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn ($e): bool => $e->type === 'user.instance.installation_failed');
    }

    public function test_install_refuses_a_container_project_and_a_second_install(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $container = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $refused = $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $container->id]);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (key 0 shows the message alone)
        $refused->assertStatus(422)->assertJsonPath('errors.0.0', WordPressInstallService::NOT_CLASSIC);

        $classic = Application::query()->create(['engine_id' => $container->engine_id, 'engine_username' => 'site2', 'domain' => 'site2.example.com', 'status' => 'active', 'onboarding_at' => now()]);
        $this->startInstall($classic);
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $again = $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $classic->id]);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (key 0 shows the message alone)
        $again->assertStatus(422)->assertJsonPath('errors.0.0', WordPressInstallService::ALREADY_INSTALLING);

        Queue::assertNotPushed(InstallWordPressJob::class);
    }

    /**
     * While another start holds the project's start lock, a
     * second one is refused like a later one; once it is released, the
     * install starts.
     */
    public function test_a_concurrent_second_install_is_refused_while_the_first_starts(): void
    {
        Queue::fake();
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => [$this->engineProject(10, 'site1')]]),
        ]);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        Application::query()->update(['onboarding_at' => now()]);
        $site = Application::query()->where('engine_username', 'site1')->firstOrFail();

        $first = Cache::lock(WordPressInstallService::START_LOCK.$site->id, 60);
        $this->assertTrue($first->get());

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:496-505)
        $second = $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $site->id, 'install_method' => 'simple',
        ]);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (key 0 shows the message alone)
        $second->assertStatus(422)->assertJsonPath('errors.0.0', WordPressInstallService::ALREADY_INSTALLING);
        $this->assertNull($site->fresh()?->wordpressInstall);
        Queue::assertNotPushed(InstallWordPressJob::class);

        $first->release();
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:496-505)
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $site->id, 'install_method' => 'simple',
        ])->assertCreated();
        Queue::assertPushed(InstallWordPressJob::class, 1);
        // The start released its lock: the next start is refused by the row it wrote, not by the lock.
        $this->assertTrue(Cache::lock(WordPressInstallService::START_LOCK.$site->id, 60)->get());
        Cache::lock(WordPressInstallService::START_LOCK.$site->id)->forceRelease();
    }

    /**
     * The CA's create sends `domain_id` of the project the domain step
     * made. A client that names any other project - its domain is another site
     * the user already runs, here a synced classic project - must not get
     * WordPress installed into it, whatever it sends.
     */
    public function test_install_refuses_a_project_the_new_site_did_not_create(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $other = $this->syncedApplication($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $refused = $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $other->id]);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (key 0 shows the message alone)
        $refused->assertStatus(422)->assertJsonPath('errors.0.0', WordPressInstallService::NOT_NEW_SITE);

        $this->assertNull($other->fresh()?->wordpressInstall);
        $this->assertSame(WordPressInstall::query()->count(), 0);
        Queue::assertNotPushed(InstallWordPressJob::class);
    }

    public function test_install_refuses_an_unknown_project_or_service_and_validates(): void
    {
        Queue::fake();
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => 1])->assertUnauthorized();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        // A project the domain step no longer finds is said in words, not a bare 404.
        $gone = $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => 999]);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (field errors)
        $gone->assertStatus(422)->assertJsonPath('errors.domain_id.0', WordPressInstallService::NO_PROJECT);
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => 999, 'domain_id' => $application->id])->assertNotFound();
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $invalid = $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $application->id, 'dir' => '../etc', 'admin_password' => 'short']);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (field errors)
        $invalid->assertStatus(422)->assertJsonValidationErrors(['dir', 'admin_password']);

        Queue::assertNotPushed(InstallWordPressJob::class);
    }

    public function test_install_refuses_a_folder_below_a_folder(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // WP-CLI makes no missing parent folder, so the Engine would refuse it after the 201.
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $nested = $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $application->id, 'dir' => 'a/b/c/d']);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (field errors)
        $nested->assertStatus(422)->assertJsonValidationErrors(['dir']);

        Queue::assertNotPushed(InstallWordPressJob::class);
    }

    public function test_install_refuses_a_version_the_panel_does_not_offer(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->application($user);
        $this->fakeEngine(offers: [['version' => '6.8.1'], ['version' => '6.7.2']]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $refused = $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
            'version' => '9.9.9',
        ]);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (field errors)
        $refused->assertStatus(422)->assertJsonValidationErrors(['version' => InstallWordPressRequest::VERSION_NOT_OFFERED]);

        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
        Queue::assertNotPushed(InstallWordPressJob::class);

        // An offered version still starts the install.
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
            'version' => '6.8.1',
        ])->assertCreated();
        $this->assertSame('6.8.1', $application->fresh()?->wordpressInstall?->params['version']);
    }

    /**
     * An offered release the project's PHP cannot run would fail at
     * `wp core install` and leave a site answering 500, so it is refused up front.
     */
    public function test_install_refuses_a_version_the_projects_php_cannot_run(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->application($user);
        $this->fakeEngine(offers: [['version' => '6.8.1'], ['version' => '4.7.40']], php: '8.4');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $refused = $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
            'version' => '4.7.40',
        ]);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (field errors)
        $refused->assertStatus(422)->assertJsonValidationErrors([
            'version' => sprintf(WordPressVersionPhpGuard::TOO_OLD_FOR_PHP, '4.7.40', '8.4', '6.7'),
        ]);
        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
        Queue::assertNotPushed(InstallWordPressJob::class);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
            'version' => '6.8.1',
        ])->assertCreated();
    }

    /**
     * A language the form does not offer is refused before anything is queued:
     * `wp core download --locale` would leave a project with no WordPress that no retry fixes.
     */
    public function test_install_refuses_a_language_the_panel_does_not_offer(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->application($user);
        $this->fakeEngine();

        foreach (['xx_YY', 'Polski!', 'pl'] as $language) {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
            $refused = $this->actingAs($user)->postJson('/api/projects/install', [
                'service_id' => VirtualService::ID,
                'domain_id' => $application->id,
                'install_method' => 'advanced',
                'language' => $language,
            ]);
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (field errors)
            $refused->assertStatus(422)->assertJsonValidationErrors(['language' => InstallWordPressRequest::LANGUAGE_NOT_OFFERED]);
        }

        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
        Queue::assertNotPushed(InstallWordPressJob::class);

        // An offered language still starts the install.
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'advanced',
            'language' => 'pl_PL',
        ])->assertCreated();
        $this->assertSame('pl_PL', $application->fresh()?->wordpressInstall?->params['locale']);
    }

    public function test_retry_install_reruns_a_failed_install_only(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->startInstall($application);
        $application->wordpressInstall?->update(['status' => WordPressInstall::FAILED, 'error' => 'boom']);
        // Engine: core/app/Http/Controllers/UserController.php:1034 -> show() (no failed deploy to run again)
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1')])]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $retry = $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install", []);
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:571 (the instance, installing again)
        $retry->assertOk()->assertJsonPath('data.async_status.installation', 'in_progress');
        Queue::assertPushed(InstallWordPressJob::class, 1);
        $this->assertSame(WordPressInstall::IN_PROGRESS, $application->fresh()?->wordpressInstall?->status);
        $this->assertNull($application->fresh()?->wordpressInstall?->error);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $again = $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install", []);
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43 (key 0 shows the message alone)
        $again->assertStatus(422)->assertJsonPath('errors.0.0', 'Cannot retry installation on this instance.');
        Queue::assertPushed(InstallWordPressJob::class, 1);
    }

    /**
     * @return array<string, array{?string, ?string}>
     */
    public static function languages(): array
    {
        return [
            'no language' => [null, null],
            'en' => ['en', null],
            'en_US' => ['en_US', null],
            'old default' => ['english', null],
            'Polish' => ['pl_PL', 'pl_PL'],
            'not a locale' => ['Polski!', null],
        ];
    }

    #[DataProvider('languages')]
    public function test_the_language_maps_to_a_wordpress_locale(?string $language, ?string $locale): void
    {
        $this->assertSame($locale, WordPressInstallService::locale($language));
    }

    /**
     * A WP Cloud site that already has WordPress and its `admin`, but no
     * theme. WordPress answers from the third question on.
     *
     * @param  list<string>  $logins  its users
     * @param  list<list<string>>  $commands  the WP-CLI commands run
     */
    private function fakeWpCloudSite(array $logins, array &$commands, int $answersFrom = 3, int $exitCode = 0): void
    {
        $types = $this->createMock(ServerTypes::class);
        $types->method('ofServer')->willReturn(ServerTypes::WP_CLOUD);
        $this->app->instance(ServerTypes::class, $types);

        $asked = 0;
        Http::fake(function (Request $request) use ($logins, &$commands, &$asked, $answersFrom, $exitCode) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'GET' && str_ends_with($path, '/wp/core')) {
                // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63 (its SSH does not answer at first)
                return ++$asked < $answersFrom ? Http::response(['message' => 'Connection refused.'], 422) : Http::response(['data' => ['installed' => true, 'version' => '6.8.1', 'state' => 'installed']]);
            }
            if (str_ends_with($path, '/wp/command')) {
                $args = $request['args'];
                $commands[] = $args;
                $stdout = match (implode(' ', array_slice($args, 0, 2))) {
                    'user list' => implode("\n", $logins)."\n",
                    'user get' => "7\n",
                    default => '',
                };

                // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run
                return Http::response(['exit_code' => $exitCode, 'stdout' => $stdout, 'stderr' => $exitCode === 0 ? '' : 'Error: no database.']);
            }
            if ($request->method() === 'GET' && str_ends_with($path, '/wp/themes')) {
                // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:74 -> index
                return Http::response(['data' => []]);
            }

            return null;
        });
        $this->fakeEngine();
    }

    public function test_a_wp_cloud_site_takes_the_form_instead_of_a_second_wordpress(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $commands = [];
        $this->fakeWpCloudSite(['admin'], $commands);
        $application = $this->application(User::factory()->create());
        $this->startInstall($application, ['admin_user' => 'maria', 'locale' => 'pl_PL', 'dir' => 'blog']);

        $this->runJob($application);

        $this->assertSame([], array_values(array_filter($this->calls, fn (string $c): bool => ! str_starts_with($c, 'GET ') && (str_contains($c, '/wp/core/') || str_contains($c, '/mysql/') || str_contains($c, '/wp/config')))));
        $this->assertCount(5, $commands);
        $this->assertSame(['user', 'list', '--field=user_login'], $commands[0]);
        $this->assertSame(['user', 'update', 'admin'], array_slice($commands[1], 0, 3));
        $this->assertSame(['user', 'create', 'maria', 'owner@example.com', '--user_pass=Secret-pass-1', '--role=administrator'], $commands[2]);
        $this->assertSame(['user', 'get', 'maria', '--field=ID'], $commands[3]);
        $this->assertSame(['user', 'delete', 'admin', '--reassign=7', '--yes'], $commands[4]);
        foreach (['blogname' => 'My blog', 'siteurl' => 'https://site1.example.com', 'home' => 'https://site1.example.com'] as $option => $value) {
            Http::assertSent(fn (Request $r): bool => $r->method() === 'PUT' && str_ends_with($r->url(), '/wp/options/'.$option) && $r['value'] === $value);
        }
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/wp/language') && $r->data() === ['language' => 'pl_PL']);
        // Without a theme the front page is empty.
        $this->assertContains('POST /api/projects/site1/wp/themes/install', $this->calls);
        $this->assertContains('POST /api/projects/site1/wp/themes/twentytwentyfive/activate', $this->calls);

        $install = $application->fresh()?->wordpressInstall;
        $this->assertSame(WordPressInstall::FINISHED, $install?->status);
        $this->assertSame('', $install->params['dir']);
        $this->assertArrayNotHasKey('admin_password', $install->params);
        $this->assertSame(Application::TYPE_WORDPRESS, $application->fresh()?->type);
    }

    public function test_a_retry_on_a_wp_cloud_site_updates_the_administrator_it_already_has(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $commands = [];
        $this->fakeWpCloudSite(['maria', 'admin'], $commands, answersFrom: 1);
        $application = $this->application(User::factory()->create());
        $this->startInstall($application, ['admin_user' => 'maria', 'theme' => 'astra']);

        $this->runJob($application);

        $this->assertSame([
            ['user', 'list', '--field=user_login'],
            ['user', 'update', 'maria', '--user_email=owner@example.com', '--user_pass=Secret-pass-1', '--role=administrator', '--skip-email'],
            ['user', 'get', 'maria', '--field=ID'],
            ['user', 'delete', 'admin', '--reassign=7', '--yes'],
        ], $commands);
        $this->assertContains('POST /api/projects/site1/wp/themes/astra/activate', $this->calls);
        $this->assertSame(WordPressInstall::FINISHED, $application->fresh()?->wordpressInstall?->status);
    }

    public function test_a_wp_cloud_site_whose_administrator_cannot_be_set_fails_with_wp_clis_reason(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $commands = [];
        $this->fakeWpCloudSite(['admin'], $commands, answersFrom: 1, exitCode: 1);
        $application = $this->application(User::factory()->create());
        $this->startInstall($application);

        $this->runJob($application);

        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
        $this->assertSame('Error: no database.', $application->fresh()?->wordpressInstall?->error);
    }

    public function test_a_wp_cloud_site_that_never_answers_fails_the_install_with_its_reason(): void
    {
        Sleep::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $commands = [];
        $this->fakeWpCloudSite(['admin'], $commands, answersFrom: 1000);
        $application = $this->application(User::factory()->create());
        $this->startInstall($application);

        $this->runJob($application);

        $this->assertSame([], $commands);
        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
        $this->assertSame('Connection refused.', $application->fresh()?->wordpressInstall?->error);
    }
}
