<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Contracts\OnboardingTemplate;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\WordPressSiteCreated;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallFromTemplateJob;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\RefusedInstall;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\NoOnboardingTemplate;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The onboarding's WordPress site made from the plan's project template
 * (OnboardingTemplate, InstallFromTemplateJob).
 *
 * Contract:
 * - CA: the domain step creates the classic project; `POST /projects/install`
 *   answers 201 with `installation: in_progress` and the CA waits for
 *   `user.instance.installation_finished|failed` on that project, as for a
 *   clean install (InstallWordPressTest).
 * - Engine: `PUT /projects/{u}/source {source:
 *   {type: project, from, copy_databases}}` fills an empty project with a copy
 *   of another (`ProjectFiller::queue`, 202 + `FillProject` task); 409
 *   `project_busy_task` while the source is being copied; `system/info`
 *   advertises `project_source_attach_copy`.
 */
final class InstallFromTemplateTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** The install form's administrator, as `WordPressInstallService::start()` records it. */
    private const array ADMIN = ['admin_user' => 'shopkeeper', 'admin_email' => 'keeper@example.com', 'admin_password' => 'correct-horse-1'];

    /** @var list<Request> */
    private array $sent = [];

    private function template(): Application
    {
        return Application::query()->forceCreate([
            'engine_id' => 1,
            'engine_username' => 'tplcopy',
            'domain' => 'tplcopy.example.com',
            'status' => 'suspended',
            'type' => Application::TYPE_WORDPRESS,
            'is_template' => true,
        ]);
    }

    private function bindTemplate(?Application $template): void
    {
        $this->app->instance(OnboardingTemplate::class, new class($template) implements OnboardingTemplate
        {
            public function __construct(private readonly ?Application $template) {}

            public function forInstall(HostingService $service, ?string $installType, ?int $templateId): ?Application
            {
                return $this->template;
            }
        });
    }

    private function fillsWithCopy(bool $fills = true): void
    {
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), [
            'features' => $fills ? [EngineFeatures::PROJECT_SOURCE, EngineFeatures::PROJECT_SOURCE_ATTACH_COPY] : [EngineFeatures::PROJECT_SOURCE],
        ]);
    }

    /**
     * The Engine: `PUT …/source` answers `$attach` ([status, body]), the
     * task 88 answers `$task`; every request is recorded.
     *
     * @param  array{int, array<string, mixed>}  $attach
     * @param  array<string, mixed>  $task
     * @param  list<array<string, mixed>>  $users  the copied site's WordPress users (`wp/users`)
     * @param  int  $usersStatus  what every `wp/users` call answers, when not 200
     */
    private function fakeEngine(array $attach = [202, []], array $task = ['status' => 'running'], array $users = [], int $usersStatus = 200): void
    {
        Http::fake(['*' => function (Request $request) use ($attach, $task, $users, $usersStatus) {
            $this->sent[] = $request;
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (str_contains($path, '/site1/wp/users') && $usersStatus !== 200) {
                // Engine: core/app/Http/Controllers/User/Wp/WordPressController.php:42 -> respond (a WP-CLI failure is a 422 on `user`)
                return Http::response(['message' => 'Error: The site is not installed.', 'errors' => ['user' => ['Error: The site is not installed.']]], $usersStatus);
            }
            if ($request->method() === 'GET' && str_ends_with($path, '/site1/wp/users')) {
                // Engine: core/app/Http/Controllers/User/Wp/WpUserController.php:76 -> index (`wp user list` rows)
                return Http::response(['data' => $users]);
            }
            if ($request->method() === 'PUT' && str_contains($path, '/site1/wp/users/')) {
                // Engine: core/app/System/Project/PhpHosting/WordPress/Users.php:120 -> update ({user, message})
                return Http::response(['data' => ['user' => basename($path), 'message' => 'Success: Updated user '.basename($path).'.']]);
            }
            if ($request->method() === 'POST' && str_ends_with($path, '/site1/wp/users')) {
                // Engine: core/app/System/Project/PhpHosting/WordPress/Users.php:74 -> create ({user, message}; the login as stored)
                return Http::response(['data' => ['user' => $request->data()['login'] ?? '', 'message' => 'Success: Created user 4.']]);
            }
            if ($request->method() === 'PUT' && str_ends_with($path, '/site1/source')) {
                // Engine: core/app/Lib/Project/ProjectFiller.php:35 -> queue (202 + FillProject task; 409/422 refusals)
                return Http::response($attach[0] === 202 ? ['data' => ['id' => 88, 'status' => 'queued', 'details' => ['action' => 'attach_copy', 'from' => 'tplcopy']]] : $attach[1], $attach[0]);
            }
            if (str_ends_with($path, '/api/tasks/88')) {
                // Engine: core/app/Http/Controllers/TaskController.php:206 -> show (the FillProject task)
                return Http::response(['data' => ['id' => 88] + $task]);
            }
            if (str_contains($path, '/projects/all')) {
                // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
                return Http::response(['data' => [$this->engineProject(10, 'site1')]]);
            }

            // Engine: core/app/Http/Controllers/User/Wp/WordPressController.php:23-40 -> respond (the Installation card's WordPress reads)
            return Http::response(['data' => []]);
        }]);
    }

    /**
     * @param  array<string, mixed>  $params  added to the recorded form (the administrator, another type)
     */
    private function filledProject(User $user, array $params = []): Application
    {
        $application = $this->domainStepProject($user);
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::IN_PROGRESS,
            'params' => $params + ['url' => 'https://site1.example.com', 'title' => 'My shop', 'template' => 'tplcopy', 'type' => Application::TYPE_WORDPRESS],
        ]);

        return $application;
    }

    private function runJob(Application $application, ?int $taskId = null): void
    {
        (new InstallFromTemplateJob($application->id, $taskId, now()->getTimestamp()))->handle(app(ApplicationSynchronizer::class));
    }

    public function test_community_has_no_onboarding_template(): void
    {
        $this->assertInstanceOf(NoOnboardingTemplate::class, app(OnboardingTemplate::class));
    }

    public function test_the_install_copies_the_template_into_the_domain_step_project(): void
    {
        Queue::fake();
        $this->bindTemplate($this->template());
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        // After the domain step: configureEngine() records an Engine without features.
        $this->fillsWithCopy();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
            'name' => 'My shop',
            'protocol' => 'https://',
        ])
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
            ->assertCreated()
            ->assertJsonPath('data.id', $application->id)
            ->assertJsonPath('data.async_status.installation', 'in_progress');

        Queue::assertPushed(InstallFromTemplateJob::class, fn (InstallFromTemplateJob $job): bool => $job->applicationId === $application->id && $job->taskId === null);
        Queue::assertNotPushed(InstallWordPressJob::class);
        $install = WordPressInstall::query()->where('application_id', $application->id)->sole();
        $this->assertSame('tplcopy', $install->params['template']);
        // No language chosen: the copy keeps the template's (Community has no plan default).
        $this->assertNull($install->params['locale']);
        // The form's administrator, by its defaults: `admin`, the user's e-mail and a generated password.
        $this->assertSame('admin', $install->params['admin_user']);
        $this->assertSame('owner@example.com', $install->params['admin_email']);
        $this->assertSame(16, strlen((string) $install->params['admin_password']));
        $this->assertSame(['My shop', 'pending'], [$application->refresh()->site_name, $application->status]);
    }

    public function test_the_install_records_the_forms_administrator_for_a_wordpress_template_only(): void
    {
        Queue::fake();
        $template = $this->template();
        $this->bindTemplate($template);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        $this->fillsWithCopy();
        $form = [
            'service_id' => VirtualService::ID, 'domain_id' => $application->id, 'install_method' => 'simple',
            'admin_username' => 'shopkeeper', 'admin_email' => 'keeper@example.com', 'admin_password' => 'correct-horse-1',
        ];

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', $form)->assertCreated();

        $install = WordPressInstall::query()->where('application_id', $application->id)->sole();
        $this->assertSame(['shopkeeper', 'keeper@example.com', 'correct-horse-1'], [$install->params['admin_user'], $install->params['admin_email'], $install->params['admin_password']]);

        // A template that is not a WordPress has no administrator to set.
        $install->delete();
        $template->forceFill(['type' => Application::TYPE_CUSTOM])->save();
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', $form)->assertCreated();

        $install = WordPressInstall::query()->where('application_id', $application->id)->sole();
        $this->assertArrayNotHasKey('admin_user', $install->params);
        $this->assertArrayNotHasKey('admin_password', $install->params);
    }

    /**
     * A template the project's Engine cannot copy in refuses the install: a
     * clean WordPress is not what the plan installs.
     */
    public function test_an_engine_that_cannot_fill_a_project_refuses_the_install(): void
    {
        Queue::fake();
        $this->bindTemplate($this->template());
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        // After the domain step: configureEngine() records an Engine without features.
        $this->fillsWithCopy(false);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
        ])
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the error alert)
            ->assertUnprocessable()
            ->assertJsonPath('errors.instance_template_id', [__('client-area::general.template_engine_outdated')]);

        Queue::assertNothingPushed();
        $this->assertSame(WordPressInstall::FAILED, $application->refresh()->wordpressInstall?->status);
    }

    /**
     * The Engine copies only within itself: a template kept on another Engine
     * refuses the install instead of a clean WordPress.
     */
    public function test_a_template_on_another_engine_refuses_the_install(): void
    {
        Queue::fake();
        $template = $this->template();
        $template->forceFill(['engine_id' => 2])->save();
        $this->bindTemplate($template);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        $this->fillsWithCopy();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
        ])
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the error alert)
            ->assertUnprocessable()
            ->assertJsonPath('errors.instance_template_id', [__('client-area::general.template_other_server')]);

        Queue::assertNothingPushed();
        $this->assertSame(WordPressInstall::FAILED, $application->refresh()->wordpressInstall?->status);
    }

    public function test_the_job_attaches_the_template_copy_and_follows_its_task(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->filledProject($user);
        $this->fakeEngine();

        $this->runJob($application);

        $put = collect($this->sent)->first(fn (Request $request): bool => $request->method() === 'PUT');
        $this->assertNotNull($put);
        $this->assertSame(['source' => ['type' => 'project', 'from' => 'tplcopy', 'copy_databases' => true]], $put->data());
        Queue::assertPushed(InstallFromTemplateJob::class, fn (InstallFromTemplateJob $job): bool => $job->taskId === 88);
    }

    public function test_a_busy_template_is_asked_again_later(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user);
        $this->fakeEngine([409, [
            'message' => "Project 'tplcopy' is being copied. Wait for it to finish.",
            'problems' => [['field' => 'project', 'code' => 'project_busy_task', 'task_id' => 70]],
        ]]);

        $this->runJob($application);

        Queue::assertPushed(InstallFromTemplateJob::class, fn (InstallFromTemplateJob $job): bool => $job->taskId === null);
        Event::assertNotDispatched(ClientAreaNotificationRequested::class);
        $this->assertSame(WordPressInstall::IN_PROGRESS, $application->wordpressInstall?->status);
    }

    public function test_a_refused_fill_fails_the_install(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user);
        $this->fakeEngine([409, [
            'message' => "Project 'site1' is not empty.",
            'problems' => [['field' => 'source.type', 'code' => 'project_not_empty', 'message' => "Project 'site1' is not empty."]],
        ]]);

        $this->runJob($application);

        Queue::assertNotPushed(InstallFromTemplateJob::class);
        $this->assertSame(WordPressInstall::FAILED, $application->wordpressInstall?->status);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FAILED_TYPE
            && $event->application->id === $application->id);
    }

    public function test_a_template_copy_with_postgresql_databases_fails_the_install_with_clear_words(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user);
        // Engine: core/app/Lib/Project/ProjectFiller.php:96-104 (422 `copy_pgsql_unsupported` on `source.copy_databases`)
        $this->fakeEngine([422, [
            'message' => "Project 'tplcopy' has PostgreSQL databases, which a fill does not copy.",
            'errors' => ['source.copy_databases' => ["Project 'tplcopy' has PostgreSQL databases, which a fill does not copy."]],
            'problems' => [['field' => 'source.copy_databases', 'code' => 'copy_pgsql_unsupported', 'message' => "Project 'tplcopy' has PostgreSQL databases, which a fill does not copy."]],
        ]]);

        $this->runJob($application);

        Queue::assertNotPushed(InstallFromTemplateJob::class);
        $this->assertSame([WordPressInstall::FAILED, EngineText::PGSQL_TEMPLATE], [$application->wordpressInstall?->status, $application->wordpressInstall?->error]);
    }

    public function test_a_completed_fill_finishes_the_install_on_the_same_project(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user);
        $this->fakeEngine(task: ['status' => 'completed', 'details' => ['action' => 'attach_copy']]);

        $this->runJob($application, 88);

        $application->refresh();
        $this->assertSame(WordPressInstall::FINISHED, $application->wordpressInstall?->status);
        $this->assertSame(Application::TYPE_WORDPRESS, $application->type);
        $title = collect($this->sent)->first(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/site1/wp/options/blogname'));
        $this->assertSame(['value' => 'My shop'], $title?->data());
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FINISHED_TYPE
            && $event->application->id === $application->id);
        Event::assertDispatched(WordPressSiteCreated::class, fn (WordPressSiteCreated $event): bool => $event->origin === WordPressSiteCreated::TEMPLATE
            && $event->application->id === $application->id);
    }

    /**
     * The copied site carries the template's users only: the form's
     * administrator goes to the user with its e-mail (the password and the
     * administrator role, the login kept), else to the user with its login
     * (the e-mail too), else a new administrator is made. The login used is
     * what the Installation Details show, and the password leaves the record.
     *
     * @param  list<array<string, mixed>>  $users
     * @param  array{0: string, 1: string, 2: array<string, mixed>}  $call  method, path's end, body
     */
    #[DataProvider('administrators')]
    public function test_a_copied_wordpress_gets_the_forms_administrator(array $users, array $call, string $login): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user, self::ADMIN);
        $this->fakeEngine(task: ['status' => 'completed', 'details' => ['action' => 'attach_copy']], users: $users);

        $this->runJob($application, 88);

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::FINISHED, $install?->status);
        $this->assertSame($login, $install?->params['admin_login']);
        $this->assertArrayNotHasKey('admin_password', $install?->params ?? []);
        $this->assertArrayNotHasKey('admin_error', $install?->params ?? []);

        $writes = array_values(array_filter($this->sent, static fn (Request $request): bool => $request->method() !== 'GET' && str_contains($request->url(), '/wp/users')));
        $this->assertCount(1, $writes);
        $this->assertSame($call[0], $writes[0]->method());
        $this->assertStringEndsWith($call[1], (string) parse_url($writes[0]->url(), PHP_URL_PATH));
        $this->assertEquals($call[2] + ['skip_plugins' => true], $writes[0]->data());

        $this->sent = [];
        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:17
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/installation-details")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/installation-details.ts:12 (the card's rows; `admin_login` is new)
            ->assertJsonPath('data.admin_login', $login)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/installation-details.ts:14 (`admin_login_error` is new)
            ->assertJsonPath('data.admin_login_error', null);
    }

    /**
     * @return array<string, array{0: list<array<string, mixed>>, 1: array{0: string, 1: string, 2: array<string, mixed>}, 2: string}>
     */
    public static function administrators(): array
    {
        $template = ['ID' => 1, 'user_login' => 'tpladmin', 'user_email' => 'template@example.net', 'roles' => 'administrator'];

        return [
            'the e-mail wins over the login' => [
                [$template, ['ID' => 3, 'user_login' => 'shopkeeper', 'user_email' => 'other@example.net', 'roles' => 'editor'], ['ID' => 2, 'user_login' => 'editor', 'user_email' => 'Keeper@Example.com', 'roles' => 'editor']],
                ['PUT', '/wp/users/2', ['password' => 'correct-horse-1', 'role' => 'administrator']],
                'editor',
            ],
            'else the login gets the e-mail too' => [
                [$template, ['ID' => 3, 'user_login' => 'Shopkeeper', 'user_email' => 'other@example.net', 'roles' => 'editor']],
                ['PUT', '/wp/users/3', ['email' => 'keeper@example.com', 'password' => 'correct-horse-1', 'role' => 'administrator']],
                'Shopkeeper',
            ],
            'else a new administrator is made' => [
                [$template],
                ['POST', '/wp/users', ['login' => 'shopkeeper', 'email' => 'keeper@example.com', 'password' => 'correct-horse-1', 'role' => 'administrator']],
                'shopkeeper',
            ],
        ];
    }

    /** The site is made either way: a WordPress that refuses the administrator is finished, with why. */
    public function test_an_administrator_wordpress_refuses_is_reported_and_the_install_still_finishes(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user, self::ADMIN);
        $this->fakeEngine(task: ['status' => 'completed', 'details' => ['action' => 'attach_copy']], usersStatus: 422);

        $this->runJob($application, 88);

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::FINISHED, $install?->status);
        $this->assertArrayNotHasKey('admin_login', $install?->params ?? []);
        $this->assertArrayNotHasKey('admin_password', $install?->params ?? []);
        $this->assertStringContainsString('not installed', (string) ($install?->params['admin_error'] ?? ''));
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FINISHED_TYPE);
    }

    /** An Engine that cannot be reached is asked again; the install waits with its password kept. */
    public function test_an_unreachable_engine_is_asked_again_for_the_administrator(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user, self::ADMIN);
        $this->fakeEngine(task: ['status' => 'completed', 'details' => ['action' => 'attach_copy']], usersStatus: 503);

        $this->runJob($application, 88);

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::IN_PROGRESS, $install?->status);
        $this->assertSame('correct-horse-1', $install?->params['admin_password']);
        Queue::assertPushed(InstallFromTemplateJob::class, fn (InstallFromTemplateJob $job): bool => $job->taskId === 88 && $job->hiccupAttempt === 1);
        Event::assertNotDispatched(ClientAreaNotificationRequested::class);

        // After a few tries the site is finished without it, and says so.
        (new InstallFromTemplateJob($application->id, 88, now()->getTimestamp(), 5))->handle(app(ApplicationSynchronizer::class));

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::FINISHED, $install?->status);
        $this->assertArrayNotHasKey('admin_password', $install?->params ?? []);
        $this->assertNotSame('', (string) ($install?->params['admin_error'] ?? ''));
    }

    /** A copy that is not a WordPress has no WordPress users to touch. */
    public function test_a_copy_that_is_not_a_wordpress_sets_no_administrator(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user, ['type' => Application::TYPE_CUSTOM]);
        $this->fakeEngine(task: ['status' => 'completed', 'details' => ['action' => 'attach_copy']]);

        $this->runJob($application, 88);

        $this->assertSame(WordPressInstall::FINISHED, $application->refresh()->wordpressInstall?->status);
        $this->assertSame([], array_filter($this->sent, static fn (Request $request): bool => str_contains($request->url(), '/wp/users')));
    }

    /** A held `installation_finished` is the listener's to send (the paid onboarding solution). */
    public function test_a_held_finished_notification_is_not_sent_by_the_fill(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        Event::listen(WordPressSiteCreated::class, fn (WordPressSiteCreated $event): bool => $event->holdFinishedNotification());
        $user = User::factory()->create();
        $application = $this->filledProject($user);
        $this->fakeEngine(task: ['status' => 'completed', 'details' => ['action' => 'attach_copy']]);

        $this->runJob($application, 88);

        $this->assertSame(WordPressInstall::FINISHED, $application->refresh()->wordpressInstall?->status);
        Event::assertNotDispatched(ClientAreaNotificationRequested::class);
    }

    public function test_a_failed_fill_fails_the_install_and_retry_fills_again(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user);
        // Engine: core/app/Models/Task.php:282-292 (`details.error` on a failed task)
        $this->fakeEngine(task: ['status' => 'failed', 'details' => ['error' => 'rsync failed in /home/site1/public_html']]);

        $this->runJob($application, 88);

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::FAILED, $install?->status);
        $this->assertStringNotContainsString('/home/site1', (string) $install?->error);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FAILED_TYPE);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install")->assertSuccessful();
        Queue::assertPushed(InstallFromTemplateJob::class, fn (InstallFromTemplateJob $job): bool => $job->applicationId === $application->id && $job->taskId === null);
        Queue::assertNotPushed(InstallWordPressJob::class);
    }

    /**
     * The template was refreshed after the install failed: its earlier copy is
     * deleted, and the retry fills the project with the new one.
     */
    public function test_a_retry_copies_the_templates_current_copy(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->filledProject($user, self::ADMIN + ['type' => Application::TYPE_WORDPRESS]);
        $application->wordpressInstall?->update(['status' => WordPressInstall::FAILED, 'error' => 'rsync failed']);
        $this->fakeEngine();
        $this->fillsWithCopy();
        $refreshed = $this->template();
        $refreshed->forceFill(['engine_username' => 'tplcopy2'])->save();
        $this->bindTemplate($refreshed);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install")->assertSuccessful();

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame([WordPressInstall::IN_PROGRESS, 'tplcopy2', 'shopkeeper'], [$install?->status, $install?->params['template'], $install?->params['admin_user']]);
    }

    /**
     * A container project cannot fill the PHP hosting project a WordPress
     * install makes; the Engine would refuse it after the client was told the
     * install had started.
     */
    public function test_a_container_projects_template_refuses_the_install(): void
    {
        Queue::fake();
        $template = $this->template();
        $template->forceFill(['type' => Application::TYPE_CUSTOM, 'engine_payload' => ['details' => ['template' => 'dind']]])->save();
        $this->bindTemplate($template);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        // After the domain step: configureEngine() records an Engine without features.
        $this->fillsWithCopy();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
        ])
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the error alert)
            ->assertUnprocessable()
            ->assertJsonPath('errors.instance_template_id', [__('client-area::general.template_other_kind')]);

        Queue::assertNothingPushed();
        $this->assertTrue(RefusedInstall::is($application->refresh()->wordpressInstall));
    }

    /** The chosen template is recorded, so a retry finds it again. */
    public function test_the_install_records_the_template_the_form_chose(): void
    {
        Queue::fake();
        $this->bindTemplate($this->template());
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        $this->fillsWithCopy();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $application->id, 'install_method' => 'advanced',
            'install_type' => 'template', 'instance_template_id' => 7,
        ])->assertCreated();

        $this->assertSame(7, $application->refresh()->wordpressInstall?->params['instance_template_id']);
    }

    /**
     * The container restarted after the site was made but before the
     * notifications went out: the restarted worker fails the job (one try),
     * and the steps after the install run again with no Engine write.
     */
    public function test_a_job_cut_off_after_the_install_finished_queues_the_remaining_steps_once(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class, WordPressSiteCreated::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user);
        $application->wordpressInstall?->update(['status' => WordPressInstall::FINISHED]);
        $this->fakeEngine(task: ['status' => 'completed', 'details' => ['action' => 'attach_copy']]);

        (new InstallFromTemplateJob($application->id, 88, now()->getTimestamp()))->failed(new MaxAttemptsExceededException('InstallFromTemplateJob has been attempted too many times.'));

        Queue::assertPushedOn(InstallFromTemplateJob::QUEUE, InstallFromTemplateJob::class, static fn (InstallFromTemplateJob $job): bool => $job->applicationId === $application->id);
        Event::assertNotDispatched(ClientAreaNotificationRequested::class);

        $resumed = Queue::pushed(InstallFromTemplateJob::class)->first();
        $this->assertInstanceOf(InstallFromTemplateJob::class, $resumed);
        $resumed->handle(app(ApplicationSynchronizer::class));

        $writes = array_values(array_map(
            static fn (Request $request): string => $request->method().' '.$request->url(),
            array_filter($this->sent, static fn (Request $request): bool => $request->method() !== 'GET'),
        ));
        $this->assertSame([], $writes, 'the template is not attached again');
        $application->refresh();
        $this->assertSame(WordPressInstall::FINISHED, $application->wordpressInstall?->status);
        $this->assertSame(Application::TYPE_WORDPRESS, $application->type);
        Event::assertDispatchedTimes(ClientAreaNotificationRequested::class, 1);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FINISHED_TYPE
            && $event->application->id === $application->id);
        Event::assertDispatched(WordPressSiteCreated::class, fn (WordPressSiteCreated $event): bool => $event->origin === WordPressSiteCreated::TEMPLATE
            && $event->application->id === $application->id);

        // A resumed run that is cut off too is not queued again.
        $resumed->failed(new MaxAttemptsExceededException('InstallFromTemplateJob has been attempted too many times.'));
        Queue::assertPushed(InstallFromTemplateJob::class, 1);
    }

    public function test_a_job_cut_off_before_the_install_finished_fails_it_visibly(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->filledProject($user);
        $this->fakeEngine();

        (new InstallFromTemplateJob($application->id, 88, now()->getTimestamp()))->failed(new MaxAttemptsExceededException('InstallFromTemplateJob has been attempted too many times.'));

        Queue::assertNotPushed(InstallFromTemplateJob::class);
        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::FAILED, $install?->status);
        $this->assertSame(InstallWordPressJob::GENERIC_FAILURE, $install?->error);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FAILED_TYPE);
    }
}
