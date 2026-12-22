<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Contracts\OnboardingTemplate;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallFromTemplateJob;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\WordPressInstallService;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\TemplateInstallFailure;
use PanelAlpha\ClientArea\Provisioning\TemplateSource;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A site made from a project template kept in the template store
 * (TemplateSource, InstallFromTemplateJob, ProjectsApi::attachTemplate and
 * createFromTemplate).
 *
 * Contract:
 * - CA: as an install from a frozen copy (InstallFromTemplateTest): `POST
 *   /projects/install` answers 201 with `installation: in_progress` and the CA
 *   waits for `user.instance.installation_finished|failed`.
 * - Engine:
 *   `PUT /projects/{u}/source {source: {type: template, container, name,
 *   wordpress?}}` fills an empty project from a template in a backup store
 *   (`TemplateRestore::queueFill`, 202 + `FillFromStored` task); `POST
 *   /projects` with the same source makes a new one
 *   (`TemplateRestore::queueProject`); the finished task carries
 *   `details.wordpress.admin_login`; `system/info` lists `backup_templates`.
 */
final class InstallFromStoredTemplateTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** @var list<Request> */
    private array $sent = [];

    /** The template the edition answers; the install service keeps the binding it was built with. */
    private ?TemplateSource $offered = null;

    private function bindTemplate(TemplateSource $template): void
    {
        $this->offered = $template;
        $this->app->instance(OnboardingTemplate::class, new class(fn (): ?TemplateSource => $this->offered) implements OnboardingTemplate
        {
            /** @param \Closure(): ?TemplateSource $template */
            public function __construct(private readonly \Closure $template) {}

            public function forInstall(HostingService $service, ?string $installType, ?int $templateId): Application|TemplateSource|null
            {
                return ($this->template)();
            }
        });
    }

    /** A WordPress template in the store, whose container is 7 on Engine 1. */
    private static function stored(bool $wordpress = true, bool $container = false): TemplateSource
    {
        return new TemplateSource([EngineConnection::DEFAULT_ID => 7], 'shop-v2', $wordpress ? Application::TYPE_WORDPRESS : Application::TYPE_CUSTOM, $wordpress, $container);
    }

    private function keepsTemplates(bool $keeps = true): void
    {
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), [
            'features' => $keeps ? [EngineFeatures::PROJECT_SOURCE, EngineFeatures::BACKUP_TEMPLATES] : [EngineFeatures::PROJECT_SOURCE],
        ]);
    }

    /**
     * The Engine: `PUT …/source` and `POST /projects` answer `$attach`
     * ([status, body]), the task 88 answers `$task`; every request is recorded.
     *
     * @param  array{int, array<string, mixed>}  $attach
     * @param  array<string, mixed>  $task
     */
    private function fakeEngine(array $attach = [202, []], array $task = ['status' => 'running']): void
    {
        Http::fake(['*' => function (Request $request) use ($attach, $task) {
            $this->sent[] = $request;
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'PUT' && str_ends_with($path, '/site1/source')) {
                // Engine: core/app/Lib/Backup/Template/TemplateRestore.php:86 -> queueFill (202 + FillFromStored task; 409/422 refusals)
                return Http::response($attach[0] === 202 ? ['data' => ['id' => 88, 'status' => 'queued', 'username' => 'site1', 'details' => ['action' => 'fill_from_template', 'source_type' => 'template', 'container_id' => 7, 'name' => 'shop-v2', 'target' => 'site1']]] : $attach[1], $attach[0]);
            }
            if ($request->method() === 'POST' && str_ends_with($path, '/api/projects')) {
                // Engine: core/app/Lib/Backup/Template/TemplateRestore.php:73 -> queueProject (202 + RestoreStoredInto task)
                return Http::response($attach[0] === 202 ? ['data' => ['id' => 88, 'status' => 'queued', 'username' => 'site9', 'details' => ['action' => 'create_from_template', 'source_type' => 'template', 'container_id' => 7, 'name' => 'shop-v2', 'target' => 'site9']]] : $attach[1], $attach[0]);
            }
            if (str_ends_with($path, '/api/tasks/88')) {
                // Engine: core/app/Http/Controllers/TaskController.php:206 -> show (the template task)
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
     * The domain step's project with an install from the store recorded on it.
     *
     * @param  array<string, mixed>  $params
     */
    private function recordedProject(User $user, array $params = []): Application
    {
        $application = $this->domainStepProject($user);
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::IN_PROGRESS,
            'params' => $params + [
                'url' => 'https://site1.example.com', 'title' => 'My shop', 'template' => 'shop-v2',
                'template_store' => ['container' => 7, 'name' => 'shop-v2'], 'type' => Application::TYPE_WORDPRESS,
                'admin_user' => 'owner', 'admin_email' => 'owner@example.com', 'admin_password' => 'Secret pw 1',
            ],
        ]);

        return $application;
    }

    private function runJob(Application $application, ?int $taskId = null): void
    {
        (new InstallFromTemplateJob($application->id, $taskId, now()->getTimestamp()))->handle(app(ApplicationSynchronizer::class));
    }

    private function sentTo(string $method, string $suffix): ?Request
    {
        foreach ($this->sent as $request) {
            if ($request->method() === $method && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), $suffix)) {
                return $request;
            }
        }

        return null;
    }

    public function test_the_source_names_the_container_of_the_engine_it_goes_to(): void
    {
        $template = new TemplateSource([1 => 7, 2 => 31], 'shop-v2', Application::TYPE_WORDPRESS, true, false);
        $admin = ['admin_user' => 'owner', 'admin_email' => 'owner@example.com', 'admin_password' => 'Secret pw 1'];

        $this->assertSame(['type' => 'template', 'container' => 7, 'name' => 'shop-v2'], $template->sourceOn(1));
        $this->assertSame(['type' => 'template', 'container' => 31, 'name' => 'shop-v2', 'wordpress' => $admin], $template->sourceOn(2, $admin));
        $this->assertNull($template->sourceOn(3));
        $this->assertFalse($template->isOn(3));
        // The Engine refuses an administrator on a template that is not WordPress.
        $this->assertSame(['type' => 'template', 'container' => 7, 'name' => 'app-v1'], (new TemplateSource([1 => 7], 'app-v1', Application::TYPE_CUSTOM, false, true))->sourceOn(1, $admin));
    }

    public function test_the_install_records_the_stored_template_and_the_customers_administrator(): void
    {
        Queue::fake();
        $this->bindTemplate(self::stored());
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        $this->keepsTemplates();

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
        $this->assertSame(['container' => 7, 'name' => 'shop-v2'], $install->params['template_store']);
        $this->assertSame('shop-v2', $install->params['template']);
        // The customer's administrator, as on a plain install: `admin`, their e-mail and a generated password.
        $this->assertSame(['admin', 'owner@example.com'], [$install->params['admin_user'], $install->params['admin_email']]);
        $this->assertGreaterThanOrEqual(8, strlen((string) $install->params['admin_password']));
    }

    public function test_an_administrator_login_the_engine_would_refuse_is_told_on_the_form(): void
    {
        Queue::fake();
        $this->bindTemplate(self::stored());
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        $this->keepsTemplates();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
            'name' => 'My shop',
            'protocol' => 'https://',
            'admin_username' => 'owner!shop',
        ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the install's error)
            ->assertJsonPath('errors.admin_username.0', WordPressInstallService::TEMPLATE_ADMIN_USER_REFUSED);
        Queue::assertNotPushed(InstallFromTemplateJob::class);
        $this->assertSame(WordPressInstall::FAILED, $application->refresh()->wordpressInstall?->status);

        // A login the Engine takes: spaces, dots, @ and hyphens.
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'install_method' => 'simple',
            'name' => 'My shop',
            'protocol' => 'https://',
            'admin_username' => 'shop owner.1@x-y',
        ])->assertCreated();
        Queue::assertPushed(InstallFromTemplateJob::class);
    }

    public function test_a_stored_template_is_refused_where_it_cannot_be_installed(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $install = fn () => $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $application->id, 'install_method' => 'simple',
        ]);

        // The Engine has no template routes.
        $this->bindTemplate(self::stored());
        $this->keepsTemplates(false);
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the error alert)
        $install()->assertStatus(422)->assertJsonValidationErrors(['instance_template_id' => __('client-area::general.template_engine_outdated')]);

        // The store is not on the project's Engine.
        $this->keepsTemplates();
        $this->bindTemplate(new TemplateSource([2 => 31], 'shop-v2', Application::TYPE_WORDPRESS, true, false));
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the error alert)
        $install()->assertStatus(422)->assertJsonValidationErrors(['instance_template_id' => __('client-area::general.template_other_server')]);

        // A container template never fills a PHP hosting project (the Engine's `source_kind_mismatch`).
        $this->bindTemplate(self::stored(wordpress: false, container: true));
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the error alert)
        $install()->assertStatus(422)->assertJsonValidationErrors(['instance_template_id' => __('client-area::general.template_other_kind')]);

        Queue::assertNotPushed(InstallFromTemplateJob::class);
        Queue::assertNotPushed(InstallWordPressJob::class);
        $this->assertSame(WordPressInstall::FAILED, $application->refresh()->wordpressInstall?->status);
    }

    public function test_the_job_fills_the_project_from_the_store_with_the_administrator_in_the_source(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->recordedProject($user);
        $this->fakeEngine();

        $this->runJob($application);

        $attach = $this->sentTo('PUT', '/site1/source');
        $this->assertNotNull($attach);
        $this->assertSame(['source' => [
            'type' => 'template', 'container' => 7, 'name' => 'shop-v2',
            'wordpress' => ['admin_user' => 'owner', 'admin_email' => 'owner@example.com', 'admin_password' => 'Secret pw 1'],
        ]], $attach->data());
        Queue::assertPushed(InstallFromTemplateJob::class, fn (InstallFromTemplateJob $job): bool => $job->taskId === 88);
    }

    public function test_a_template_that_is_not_wordpress_sends_no_administrator(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->recordedProject($user, ['admin_user' => null, 'admin_email' => null, 'admin_password' => null, 'type' => Application::TYPE_CUSTOM]);
        $this->fakeEngine();

        $this->runJob($application);

        $this->assertSame(['source' => ['type' => 'template', 'container' => 7, 'name' => 'shop-v2']], $this->sentTo('PUT', '/site1/source')?->data());
    }

    public function test_the_finished_fill_keeps_the_login_the_engine_used_and_drops_the_password(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->recordedProject($user);
        // Engine: core/app/Lib/Backup/Template/TemplateRestore.php:152 (`wordpress.admin_login`, the login the rule used)
        $this->fakeEngine(task: ['status' => 'completed', 'details' => ['action' => 'fill_from_template', 'wordpress' => ['admin_login' => 'shopkeeper']]]);

        $this->runJob($application, 88);

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::FINISHED, $install?->status);
        // An existing template user had the e-mail: its login is the customer's, not the requested `owner`.
        $this->assertSame('shopkeeper', $install?->params['admin_login']);
        $this->assertArrayNotHasKey('admin_password', $install->params ?? []);
        $this->assertSame(Application::TYPE_WORDPRESS, $application->type);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FINISHED_TYPE);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:17
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/installation-details")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/installation-details.ts:12 (the card's rows; `admin_login` is new)
            ->assertJsonPath('data.admin_login', 'shopkeeper')
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/installation-details.ts:14 (`admin_login_error` is new)
            ->assertJsonPath('data.admin_login_error', null);
    }

    public function test_an_administrator_the_engine_could_not_set_is_recorded_and_the_site_is_made(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->recordedProject($user);
        // Engine: core/app/Lib/Backup/Template/TemplateRestore.php:152 (`wordpress.admin_error`; the project is still made)
        $this->fakeEngine(task: ['status' => 'completed', 'details' => ['wordpress' => ['admin_error' => 'wp user create failed in /home/site1/public_html']]]);

        $this->runJob($application, 88);

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::FINISHED, $install?->status);
        $this->assertArrayNotHasKey('admin_login', $install->params ?? []);
        $this->assertStringNotContainsString('/home/site1', (string) ($install->params['admin_error'] ?? ''));
        $this->assertNotSame('', (string) ($install->params['admin_error'] ?? ''));
    }

    public function test_a_damaged_template_fails_the_restore_with_a_clear_message(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->recordedProject($user);
        // Engine: core/app/System/Project/Backup/BackupTransfer.php:153 (`Checksum mismatch`: corrupt data shows only as a failed restore task)
        $this->fakeEngine(task: ['status' => 'failed', 'details' => ['error' => 'Checksum mismatch']]);

        $this->runJob($application, 88);

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::FAILED, $install?->status);
        $this->assertSame(__('client-area::general.template_damaged'), $install?->error);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FAILED_TYPE
            && $event->message === __('client-area::general.template_damaged'));

        // The failed fill left the project empty: retry fills it again, with the administrator still on record.
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install")->assertSuccessful();
        Queue::assertPushed(InstallFromTemplateJob::class, fn (InstallFromTemplateJob $job): bool => $job->applicationId === $application->id && $job->taskId === null);
        $this->assertSame('Secret pw 1', $application->refresh()->wordpressInstall?->params['admin_password']);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function refusals(): array
    {
        return [
            'template gone' => [422, 'template_not_found', 'template_missing'],
            'manifest not taken' => [422, 'manifest_invalid', 'template_damaged'],
            'another runtime' => [422, 'source_kind_mismatch', 'template_other_kind'],
            'project not empty' => [409, 'project_not_empty', 'template_project_not_empty'],
            'project not eligible' => [409, 'project_not_eligible', 'template_project_not_empty'],
            'store unreachable' => [502, 'store_unreachable', 'template_store_unreachable'],
            'store container gone' => [422, 'container_not_found', 'template_store_unreachable'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_a_refused_fill_fails_the_install_with_the_refusals_own_words(int $status, string $code, string $message): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->recordedProject($user);
        $this->fakeEngine([$status, [
            'message' => 'Refused.',
            'errors' => ['source.name' => ['Refused.']],
            'problems' => [['field' => 'source.name', 'code' => $code, 'message' => 'Refused.']],
        ]]);

        $this->runJob($application);

        // Not asked again, a 502 `store_unreachable` included.
        Queue::assertNotPushed(InstallFromTemplateJob::class);
        $install = $application->refresh()->wordpressInstall;
        $this->assertSame(WordPressInstall::FAILED, $install?->status);
        $this->assertSame(__('client-area::general.'.$message), $install?->error);
    }

    public function test_a_template_with_postgresql_databases_fails_the_install_with_clear_words(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->recordedProject($user);
        // Engine: core/app/Lib/Backup/Template/TemplateRestore.php:168-171 (`restore_into_pgsql_unsupported` named on the source's field, `source.name`)
        $this->fakeEngine([422, [
            'message' => 'Refused.',
            'errors' => ['source.name' => ['Refused.']],
            'problems' => [['field' => 'source.name', 'code' => 'restore_into_pgsql_unsupported', 'message' => 'Refused.']],
        ]]);

        $this->runJob($application);

        Queue::assertNotPushed(InstallFromTemplateJob::class);
        $install = $application->refresh()->wordpressInstall;
        $this->assertSame([WordPressInstall::FAILED, EngineText::PGSQL_TEMPLATE], [$install?->status, $install?->error]);
    }

    public function test_a_restore_task_refused_for_postgresql_databases_reads_as_the_templates(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->recordedProject($user);
        // Engine: core/app/Lib/Task/FailureCode.php:59-64 (a refusal's code is the failed task's `details.error_code`)
        $this->fakeEngine(task: ['status' => 'failed', 'details' => ['error' => "Template 'shop-v2' holds PostgreSQL databases (site1_shop).", 'error_code' => 'restore_into_pgsql_unsupported']]);

        $this->runJob($application, 88);

        $install = $application->refresh()->wordpressInstall;
        $this->assertSame([WordPressInstall::FAILED, EngineText::PGSQL_TEMPLATE], [$install?->status, $install?->error]);
    }

    public function test_a_failed_new_project_stays_failed_on_the_engine_and_is_not_filled_again(): void
    {
        Queue::fake();
        Event::fake([ClientAreaNotificationRequested::class]);
        $user = User::factory()->create();
        $application = $this->recordedProject($user, ['new_project' => true]);
        // Engine: core/app/Lib/Backup/Template/TemplateRestore.php:101 -> restoreProject (a failed restore leaves the project failed)
        $this->fakeEngine(task: ['status' => 'failed', 'details' => ['error' => 'Checksum mismatch']]);

        $this->runJob($application, 88);

        // The install record goes (there is nothing to fill again); the project's row stays and the owner is told.
        $this->assertNull($application->refresh()->wordpressInstall);
        $this->assertNotNull($this->sentTo('GET', '/projects/all'));
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $event): bool => $event->type === InstallWordPressJob::FAILED_TYPE
            && $event->message === __('client-area::general.template_damaged'));
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install")->assertStatus(422);
        Queue::assertNotPushed(InstallFromTemplateJob::class);
    }

    public function test_a_new_project_from_a_template_sends_only_what_the_engine_takes(): void
    {
        $this->configureEngine();
        $this->keepsTemplates();
        $this->fakeEngine();
        $projects = new ProjectsApi(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID));
        $this->assertTrue($projects->restoresTemplates());
        $source = self::stored()->sourceOn(EngineConnection::DEFAULT_ID, ['admin_user' => 'owner', 'admin_email' => 'owner@example.com', 'admin_password' => 'Secret pw 1']);
        $this->assertNotNull($source);

        $response = $projects->createFromTemplate($source, ['name' => 'site9', 'domain' => 'site9.example.com'], ['disk_space_limit' => 2048, 'template' => 'dind']);

        $this->assertSame(88, $response->json('data.id'));
        $body = $this->sentTo('POST', '/api/projects')?->data() ?? [];
        $this->assertSame($source, $body['source']);
        // Only `domain.name`: the Engine refuses `domain.tunnel`, `runtime`, `build`, `network` and `site_password` with a template.
        $this->assertSame(['name' => 'site9.example.com'], $body['domain']);
        $this->assertSame('site9', $body['name']);
        $this->assertSame(['disk' => 2048], $body['limits']);
        $this->assertSame([], array_diff(array_keys($body), ['source', 'name', 'domain', 'email', 'limits', 'settings']));

        $projects->attachTemplate(new EngineProject(EngineConnection::DEFAULT_ID, 'site1'), $source);
        $this->assertSame(['source' => $source], $this->sentTo('PUT', '/site1/source')?->data());
    }

    public function test_the_failure_words_follow_the_engines_codes(): void
    {
        $problem = static fn (string $code): array => [['field' => 'source.name', 'code' => $code, 'message' => 'Refused.']];

        $this->assertSame('template_not_found', TemplateInstallFailure::code(new EngineValidationException('Refused.', ['source.name' => ['Refused.']], $problem('template_not_found'))));
        $this->assertTrue(TemplateInstallFailure::storeUnreachable(new EngineRequestException(502, 'Unreachable.', null, null, $problem('store_unreachable'))));
        $this->assertFalse(TemplateInstallFailure::storeUnreachable(new EngineRequestException(502, 'Bad gateway.')));
        // A code the class has no words for keeps the Engine's message.
        $this->assertSame('Database exists.', TemplateInstallFailure::refusal(new EngineRequestException(409, 'Database exists.', null, null, $problem('database_exists'))));
        $this->assertSame(__('client-area::general.template_damaged'), TemplateInstallFailure::task('Item files.tar.gz: Checksum mismatch'));
        $this->assertSame(__('client-area::general.template_changed'), TemplateInstallFailure::task("Template 'shop-v2' changed since this task was queued; it was not restored."));
        $this->assertNull(TemplateInstallFailure::task(null));
        $this->assertStringNotContainsString('/home/site1', (string) TemplateInstallFailure::task('rsync failed in /home/site1/public_html'));
    }
}
