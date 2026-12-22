<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\OnboardingGate;
use PanelAlpha\ClientArea\Projects\WordPressInstallService;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\SimpleServiceOnboarding;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The branches a paid plan's onboarding opens (the contract is bound by the
 * paid edition; the tests bind a plan that answers differently from Community's
 * `SimpleServiceOnboarding`): a domain left to the plan or the Engine, a
 * blacklist, the advanced install form, blocked themes and project types.
 */
class PlanOnboardingSeamGapsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $fields  overrides of the plan's `homeFields()`
     * @param  list<string>  $blockedThemes
     */
    private function bindPlan(
        string $mode = ServiceOnboarding::SIMPLE,
        array $fields = [],
        ?string $generatedDomain = null,
        array $blockedThemes = [],
        bool $allowsDomain = true,
        bool $allowsType = true,
    ): void {
        $this->app->instance(ServiceOnboarding::class, new class($mode, $fields, $generatedDomain, $blockedThemes, $allowsDomain, $allowsType) implements ServiceOnboarding
        {
            private SimpleServiceOnboarding $free;

            /**
             * @param  array<string, mixed>  $fields
             * @param  list<string>  $blockedThemes
             */
            public function __construct(
                private string $mode,
                private array $fields,
                private ?string $generatedDomain,
                private array $blockedThemes,
                private bool $allowsDomain,
                private bool $allowsType,
            ) {
                $this->free = new SimpleServiceOnboarding;
            }

            public function mode(HostingService $service): string
            {
                return $this->mode;
            }

            public function homeFields(HostingService $service): array
            {
                $home = $this->free->homeFields($service);
                foreach ($this->fields as $key => $value) {
                    $home[$key] = is_array($value) && is_array($home[$key] ?? null) ? array_replace_recursive($home[$key], $value) : $value;
                }

                return $home;
            }

            public function blockedThemes(HostingService $service): array
            {
                return $this->blockedThemes;
            }

            public function generatedDomain(HostingService $service, ?string $siteName): ?string
            {
                return $this->generatedDomain;
            }

            public function allowsDomain(HostingService $service, string $domain): bool
            {
                return $this->allowsDomain;
            }

            public function siteName(HostingService $service, ?string $name, array $taken): ?string
            {
                return $name;
            }

            public function allowsProjectType(HostingService $service, string $type): bool
            {
                return $this->allowsType;
            }

            public function hasExternalWordPressBuilder(HostingService $service): bool
            {
                return false;
            }
        });
    }

    public function test_a_plan_that_generates_the_domain_creates_the_project_on_it(): void
    {
        $this->bindPlan(fields: ['ask_for_domain' => false], generatedDomain: 'generated.example.com');
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll (UserCollection)
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'generated']], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:163
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['name' => 'My Blog'])
            ->assertStatus(202)
            ->assertJsonPath('data.domain', 'generated.example.com');
    }

    public function test_a_plan_that_leaves_the_domain_to_the_engine_creates_the_project_without_one(): void
    {
        $this->bindPlan(fields: ['ask_for_domain' => false], generatedDomain: null);
        $this->configureEngine();
        $finished = $this->engineProject(77, 'myblog', ['domain' => 'myblog.panelalpha.online', 'status' => 'active', 'details' => ['domain' => 'myblog.panelalpha.online']]);
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll (UserCollection)
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 77, 'username' => 'myblog', 'details' => ['username' => 'myblog', 'domain' => 'myblog.panelalpha.online']]], 202),
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> tasks show (TaskResource)
            'engine.example.com/api/tasks/77' => Http::response(['data' => ['id' => 77, 'status' => 'completed']]),
            // Engine: core/app/Http/Controllers/UserController.php:1310 -> projects show (UserResource)
            'engine.example.com/api/projects/myblog' => Http::response(['data' => $finished]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:163
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['name' => 'My Blog'])
            ->assertStatus(202)
            ->assertJsonPath('data.domain', 'myblog.panelalpha.online');
    }

    public function test_a_plan_blacklist_refuses_the_domain_before_the_engine_is_asked(): void
    {
        $this->bindPlan(allowsDomain: false);
        $this->configureEngine();
        Http::fake();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:310 (the error alert)
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => 'WWW.Shop.example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('domain');
        Http::assertNothingSent();
    }

    public function test_a_git_domain_step_with_a_bad_repository_address_is_refused(): void
    {
        $this->configureEngine();
        Http::fake();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:310 (the error alert)
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => 'shop.example.com', 'source_type' => 'git', 'repo_url' => 'not a repository'])
            ->assertStatus(422)
            ->assertJsonPath('errors.repo_url.0', 'Invalid repository URL.');
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
    }

    public function test_the_theme_browser_leaves_out_the_themes_a_plan_blocks(): void
    {
        $this->bindPlan(blockedThemes: ['twentytwenty']);
        $this->configureEngine();
        Http::fake([
            // External: api.wordpress.org (WordPress.org themes info API)
            'api.wordpress.org/themes/info/*' => Http::response(['info' => ['page' => 1, 'pages' => 1, 'results' => 2], 'themes' => [
                ['slug' => 'twentytwenty', 'name' => 'Twenty Twenty'],
                ['slug' => 'astra', 'name' => 'Astra'],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:83
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:83
        $response = $this->actingAs(User::factory()->create())
            ->getJson('/api/projects/onboarding/themes?service_id='.VirtualService::ID)
            ->assertOk();

        $this->assertSame(['astra'], array_column($response->json('data'), 'slug'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function advancedInstallTypes(): array
    {
        return [
            // The edition gives no template (Community's NoOnboardingTemplate): refused, not a clean install.
            'a template' => ['template', 'instance_template_id'],
            'a clone' => ['clone', 'install_type'],
        ];
    }

    #[DataProvider('advancedInstallTypes')]
    public function test_the_advanced_install_form_refuses_a_template_and_a_clone(string $type, string $field): void
    {
        Queue::fake();
        $this->bindPlan(mode: ServiceOnboarding::ADVANCED);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:496-505)
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $application->id, 'install_type' => $type,
        ])
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (response.data.data)
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);

        Queue::assertNotPushed(InstallWordPressJob::class);
    }

    /**
     * A template the plan does not give (none, a disabled or an unknown one) is
     * refused in the simple form too: the client asked for that site, not a
     * clean WordPress.
     */
    public function test_the_simple_install_form_refuses_a_template_it_does_not_give(): void
    {
        Queue::fake();
        $this->bindPlan(mode: ServiceOnboarding::SIMPLE);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:713-730 `install_type`, `instance_template_id`)
        $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $application->id, 'install_type' => 'template', 'instance_template_id' => 999,
        ])
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the error alert)
            ->assertStatus(422)
            ->assertJsonPath('errors.instance_template_id', [__('client-area::general.template_not_offered')]);

        Queue::assertNotPushed(InstallWordPressJob::class);
        $this->assertSame(WordPressInstall::FAILED, $application->fresh()?->wordpressInstall?->status);
    }

    /**
     * @return array<string, array{string, int, ?string}>
     */
    public static function databaseNames(): array
    {
        return [
            'a good name' => ['blog', 201, null],
            'a name that starts with a digit' => ['1blog', 422, WordPressInstallService::DB_NAME_INVALID],
            'a name with a space' => ['my blog', 422, WordPressInstallService::DB_NAME_INVALID],
            'a name past 64 characters with the prefix' => [str_repeat('a', 60), 422, WordPressInstallService::DB_NAME_TOO_LONG],
        ];
    }

    #[DataProvider('databaseNames')]
    public function test_the_advanced_form_checks_the_typed_database_name(string $name, int $status, ?string $error): void
    {
        Queue::fake();
        $this->bindPlan(mode: ServiceOnboarding::ADVANCED, fields: ['standard_fields' => ['database_name' => true]]);
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:496-505)
        $response = $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $application->id, 'db_name' => $name,
        ]);

        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (response.data.data)
        $response->assertStatus($status);
        if ($error === null) {
            $this->assertSame($name, $application->refresh()->wordpressInstall?->params['db_name']);
        } else {
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            $response->assertJsonValidationErrors(['db_name' => $error]);
        }
    }

    public function test_an_install_without_any_admin_email_is_refused(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => '']);
        $application = $this->domainStepProject($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:496-505)
        $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $application->id])
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (response.data.data)
            ->assertStatus(422)
            ->assertJsonValidationErrors('admin_email');
    }

    public function test_a_plan_that_does_not_allow_a_project_type_refuses_it(): void
    {
        $this->bindPlan(allowsType: false);
        try {
            app(OnboardingGate::class)->assertProjectType($this->hostingService(), ServiceOnboarding::TYPE_GIT);
            $this->fail('The plan must refuse the project type.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
    }

    private function hostingService(): HostingService
    {
        $user = User::factory()->create();
        $service = app(ServiceDirectory::class)->findForUser($user, VirtualService::ID);
        $this->assertNotNull($service);

        return $service;
    }

    public function test_the_git_step_sends_its_repository_when_the_server_picks_the_domain(): void
    {
        $this->bindPlan(fields: ['ask_for_domain' => false]);
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)]]);
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll; :300 -> storeAsync
        Http::fake([
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'shop']], 202),
        ]);
        $user = User::factory()->create();
        $step = fn (array $body) => $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['source_type' => 'git', 'name' => 'shop', ...$body])
            ->assertStatus(202);

        $step(['repo_url' => 'https://github.com/example/site.git', 'branch' => 'main', 'token' => 'ghp_secret']);

        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects')
            && ($request['git_repo'] ?? null) === 'https://github.com/example/site.git'
            && $request['git_branch'] === 'main' && $request['git_token'] === 'ghp_secret' && ! isset($request['domain']));
        $application = Application::query()->where('engine_username', 'shop')->sole();
        $this->assertSame('https://github.com/example/site.git', $application->git_source);
        $this->assertFalse($application->waitsForRepository());

        // Without one, the project waits for it, as on a domain the client chose.
        $application->delete();
        $step([]);
        $this->assertTrue(Application::query()->where('engine_username', 'shop')->sole()->waitsForRepository());
    }
}
