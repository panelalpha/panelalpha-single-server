<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\EngineGitSourceAttacher;
use PanelAlpha\ClientArea\Projects\OnboardingDeployService;
use PanelAlpha\ClientArea\Projects\OnboardingDomainStep;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The onboarding steps as services, for a caller without a Client Area request: `startFromGit()` also
 * answers the Engine task the install follows, and `OnboardingDomainStep` answers the create task
 * without waiting for it.
 */
final class OnboardingStartTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const REPO = 'https://github.com/example/site.git';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_start_from_git_without_a_domain_answers_the_create_task(): void
    {
        $user = User::factory()->create();
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)]]);
        $this->fakeEngineDeploys('sitex');
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 55,
                'username' => 'sitex',
                'details' => ['username' => 'sitex', 'domain' => 'sitex.panelalpha.online', 'action' => 'deploy'],
            ]], 202),
        ]);

        $start = app(OnboardingDeployService::class)->startFromGit($user, [
            'service_id' => VirtualService::ID,
            'source_type' => 'git',
            'repo_url' => self::REPO,
            'branch' => 'main',
        ]);

        $this->assertSame(55, $start->taskId);
        $this->assertSame('sitex', $start->application->engine_username);
        $this->assertSame(self::REPO, $start->application->git_source);
        Http::assertSentCount(1);
    }

    public function test_start_from_git_onto_the_domain_steps_project_answers_the_attach_task(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $this->fakeEngineDeploys('site1');
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)]]);
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:1045 -> attachSource (202 + TaskResource)
            'engine.example.com/api/projects/site1/source' => Http::response(['data' => ['id' => 9, 'status' => 'queued']], 202),
        ]);

        $start = app(OnboardingDeployService::class)->startFromGit($user, [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'source_type' => 'git',
            'repo_url' => self::REPO,
        ]);

        $this->assertSame(9, $start->taskId);
        $this->assertSame($application->id, $start->application->id);
    }

    /** The Engine keeps the git deploys of a project that was disconnected from git since. */
    public function test_start_from_git_onto_a_project_disconnected_from_git_attaches_the_repository(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $this->assertNull($application->gitRepositoryUrl());
        $this->fakeEngineDeploys('site1', [$this->engineDeploy(['source' => 'git', 'status' => 'success'])]);
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)]]);
        // Engine: core/app/Http/Controllers/UserController.php:1045 -> attachSource (202 + TaskResource)
        Http::fake(['engine.example.com/api/projects/site1/source' => Http::response(['data' => ['id' => 9, 'status' => 'queued']], 202)]);

        $start = app(OnboardingDeployService::class)->startFromGit($user, $this->gitDeployOnto($application));

        $this->assertSame(9, $start->taskId);
        $this->assertSame(self::REPO, $application->fresh()?->gitRepositoryUrl());
    }

    public function test_start_from_git_says_so_when_the_engine_takes_no_repository_for_a_disconnected_project(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind', 'deployment_status' => 'success']]);
        $this->fakeEngineDeploys('site1', [$this->engineDeploy(['source' => 'git', 'status' => 'success'])]);
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)]]);
        // Engine: core/app/Lib/Project/SourceAttacher.php:95-102 -> a project that produced an application is not eligible
        Http::fake(['engine.example.com/api/projects/site1/source' => Http::response([
            'message' => 'Not eligible.', 'problems' => [['field' => 'git_repo', 'code' => 'project_not_eligible', 'message' => 'Not eligible.']],
        ], 409)]);

        $this->expectExceptionObject(ValidationException::withMessages(['git_repo' => [EngineGitSourceAttacher::CLASSIC_REFUSAL]]));
        app(OnboardingDeployService::class)->startFromGit($user, $this->gitDeployOnto($application));
    }

    /** @return array<string, mixed> */
    private function gitDeployOnto(Application $application): array
    {
        return ['service_id' => VirtualService::ID, 'domain_id' => $application->id, 'source_type' => 'git', 'repo_url' => self::REPO];
    }

    public function test_the_domain_step_answers_the_create_task(): void
    {
        $user = User::factory()->create();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll (UserCollection)
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 61, 'username' => 'shop']], 202),
        ]);

        $result = app(OnboardingDomainStep::class)->create($user, $this->service($user), ['domain' => 'shop.example.com']);

        $this->assertSame(61, $result->taskId);
        $this->assertSame('shop', $result->application->engine_username);
        // The plain domain step's classic project, with the marker a later git deploy reads.
        $this->assertNotNull($result->application->onboarding_at);
    }

    public function test_the_container_project_answers_its_create_task_without_waiting(): void
    {
        $user = User::factory()->create();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 77,
                'username' => 'mycrm',
                'details' => ['username' => 'mycrm', 'domain' => 'mycrm.panelalpha.online', 'action' => 'deploy'],
            ]], 202),
        ]);

        $result = app(OnboardingDomainStep::class)->createContainer($user, $this->service($user), 'My CRM');

        $this->assertSame(77, $result->taskId);
        // Named like the Engine names it; the create task is not polled.
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/projects')
            && $request['template'] === 'dind'
            && $request['name'] === 'mycrm');
        Http::assertSentCount(1);
        // Only a caller that waits for the uploads sets the files-onboarding marker.
        $this->assertNull(Application::query()->where('engine_username', 'mycrm')->sole()->onboarding_files_at);
    }

    /**
     * The files source of the domain step is the container
     * project itself – on the domain the CA asked for when it sends one, else
     * with an Engine-allocated domain – so the upload that follows finds it in
     * files onboarding.
     */
    public function test_the_files_source_is_created_by_the_domain_step(): void
    {
        $user = User::factory()->create();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 81,
                'username' => 'site',
                'details' => ['username' => 'site', 'domain' => 'files.example.com'],
            ]], 202),
        ]);

        $result = app(OnboardingDomainStep::class)->create($user, $this->service($user), [
            'source_type' => 'files',
            'domain' => 'files.example.com',
            'name' => 'site.zip',
        ]);

        $this->assertSame(81, $result->taskId);
        $this->assertSame('files.example.com', $result->application->domain);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/projects')
            && $request['template'] === 'dind'
            && $request['domain'] === 'files.example.com');
        // The controller's create follower sets the marker; the step leaves it to
        // the caller (createContainer() without a domain behaves the same).
        $this->assertNull($result->application->onboarding_files_at);
    }

    private function service(User $user): HostingService
    {
        $service = app(ServiceDirectory::class)->findForUser($user, VirtualService::ID);
        $this->assertNotNull($service);

        return $service;
    }
}
