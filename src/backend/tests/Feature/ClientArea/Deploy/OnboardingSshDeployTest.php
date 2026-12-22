<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\Application\DeleteProjectJob;
use PanelAlpha\ClientArea\Jobs\Application\WatchDeployJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\GitService;
use PanelAlpha\ClientArea\Projects\OnboardingDeployService;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Deploy-key (SSH) onboarding: the wizard creates
 * the container project without a repository (or reuses the domain step's) and
 * shows its deploy key, then the project's own `git/env-example` and
 * `git/deploy` finish the onboarding.
 *
 * Contract:
 *  - CA `Generate key`: `Api.post('/instances/deploy-key', {service_id,
 *    domain_id, shared_access, repo_url})`, reads `data.project` and
 *    `data.deploy_key.{public_key, fingerprint}`.
 *  - Engine `POST /projects` (`template: dind`, no `git_repo`; 202 + Task) and
 *    `POST /projects/{u}/git/deploy-key` (201/200 `{created, public_key,
 *    fingerprint, hosts}`, `GitController::deployKey`).
 *  - CA env step: `GET /instances/{id}/git/env-example` → `{has_example,
 *    variables:[{key, value}]}`, read from the checkout `project/.env.example`.
 *  - CA deploy: `POST /instances/{id}/git/deploy {branch, env_vars}` → the
 *    Engine `PUT env-vars` (`apply: none`), then `PUT git/change-branch` (another
 *    branch) or `POST rebuild`, followed as an installation (`installation_*`).
 */
class OnboardingSshDeployTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const KEY = 'ssh-ed25519 AAAA panelalpha-site1';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // The repository host runs through the HostGuard; the fake keeps the
        // tests off DNS.
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)], 'git.example.org' => [TestNetwork::routable(36)]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function deployKeyBody(?int $domainId = null, string $repoUrl = 'git@github.com:acme/site.git'): array
    {
        return array_filter([
            'service_id' => VirtualService::ID,
            'domain_id' => $domainId,
            'shared_access' => [],
            'repo_url' => $repoUrl,
        ], static fn ($v) => $v !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private function engineKey(): array
    {
        // Engine: core/app/Http/Controllers/User/GitController.php:445 -> GitController::deployKey (201 new / 200 existing)
        return ['data' => [
            'created' => true,
            'public_key' => self::KEY,
            'fingerprint' => 'SHA256:abc',
            'hosts' => [['host' => 'github.com', 'pinned' => 'published']],
        ]];
    }

    /**
     * A container project connected over SSH on branch `main`.
     */
    private function connectedApplication(User $user): Application
    {
        $application = $this->syncedApplication($user, 'site1', ['details' => [
            'template' => 'dind',
            'git_repo' => 'ssh://git@github.com/acme/site.git',
            'git_branch' => 'main',
        ]]);

        return $application;
    }

    public function test_generate_key_without_a_domain_creates_the_project_without_a_repo_and_returns_its_key(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        $this->fakeEngineDeploys('sitex');

        // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
        Http::fake([
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 55,
                'username' => 'sitex',
                'details' => ['username' => 'sitex', 'domain' => 'sitex.panelalpha.online', 'action' => 'deploy'],
            ]], 202),
            'engine.example.com/api/projects/sitex/git/deploy-key' => Http::response($this->engineKey(), 201),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:527 (Generate key)
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingDeployFromGitModal.vue:149 (data.project, data.deploy_key.public_key / fingerprint)
        $this->actingAs($user)
            ->postJson('/api/instances/deploy-key', $this->deployKeyBody())
            ->assertOk()
            ->assertJsonPath('data.project.id', Application::query()->where('engine_username', 'sitex')->value('id'))
            ->assertJsonPath('data.deploy_key.public_key', self::KEY)
            ->assertJsonPath('data.deploy_key.fingerprint', 'SHA256:abc')
            ->assertJsonPath('data.deploy_key.created', true);

        // One create call: the container template and no git fields at all.
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/projects')
            && $request['template'] === 'dind'
            && ! array_key_exists('git_repo', $request->data())
            && ! array_key_exists('git_branch', $request->data())
            && ! array_key_exists('git_token', $request->data()));
        // github.com is a known forge: no `host` is pinned.
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sitex/git/deploy-key')
            && ! array_key_exists('host', $request->data()));
    }

    /**
     * A double submit of Generate key: the second request finds the
     * service's create lock taken and is refused before any Engine call.
     */
    public function test_generate_key_while_another_create_of_the_service_runs_is_refused_without_an_engine_call(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();
        Http::fake();

        $lock = Cache::lock(OnboardingDeployService::createLockKey($user, VirtualService::ID), 30);
        $this->assertTrue($lock->get());

        try {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:526 (Generate key)
            // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingDeployFromGitModal.vue:356 (the refusal under the form)
            $this->actingAs($user)
                ->postJson('/api/projects/deploy-key', $this->deployKeyBody())
                ->assertStatus(422)
                ->assertJsonPath('errors.service_id.0', 'A project is already being created for this service. Try again in a moment.');
        } finally {
            $lock->release();
        }

        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects'));
        $this->assertSame(0, Application::query()->count());
    }

    /**
     * The project made only to hold the key goes again when the Engine cannot
     * pin the host: the refusal leaves no `app<number>` project behind.
     */
    public function test_a_key_the_engine_refuses_removes_the_project_made_for_it(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();

        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 55,
                'username' => 'sitex',
                'details' => ['username' => 'sitex', 'domain' => 'sitex.panelalpha.online', 'action' => 'deploy'],
            ]], 202),
            // Engine: core/app/Lib/Git/DeployKey.php:256 (422 problems[] host_unreachable)
            'engine.example.com/api/projects/sitex/git/deploy-key' => Http::response([
                'message' => 'Could not reach the host.',
                'errors' => ['host' => ['Could not reach the host.']],
                'problems' => [['field' => 'host', 'code' => 'host_unreachable', 'message' => 'Could not reach the host.']],
            ], 422),
            // Engine: core/app/Http/Controllers/UserController.php:1425 -> destroy
            'engine.example.com/api/projects/sitex' => Http::response(null, 204),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:527 (Generate key)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson('/api/projects/deploy-key', $this->deployKeyBody(null, 'ssh://git@git.example.org/acme/site.git'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['repo_url']);

        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/api/projects/sitex'));
        $this->assertSame(0, Application::query()->where('engine_username', 'sitex')->count());
    }

    /**
     * The Engine is usually still creating the project when the key is
     * refused: the delete waits until the project is idle.
     */
    public function test_a_refused_key_on_a_project_still_being_created_deletes_it_once_idle(): void
    {
        $this->configureEngine();
        Queue::fake();
        $user = User::factory()->create();

        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 55,
                'username' => 'sitex',
                'details' => ['username' => 'sitex', 'domain' => 'sitex.panelalpha.online', 'action' => 'deploy'],
            ]], 202),
            // Engine: core/app/Lib/Git/DeployKey.php:256 (422 problems[] host_unreachable)
            'engine.example.com/api/projects/sitex/git/deploy-key' => Http::response([
                'message' => 'Could not reach the host.',
                'errors' => ['host' => ['Could not reach the host.']],
                'problems' => [['field' => 'host', 'code' => 'host_unreachable', 'message' => 'Could not reach the host.']],
            ], 422),
            // Engine: core/app/Http/Controllers/UserController.php:1425 -> destroy (409 while the create task runs)
            'engine.example.com/api/projects/sitex' => Http::response(['message' => 'The project is busy.'], 409),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:527 (Generate key)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson('/api/projects/deploy-key', $this->deployKeyBody(null, 'ssh://git@git.example.org/acme/site.git'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['repo_url']);

        $id = Application::query()->where('engine_username', 'sitex')->value('id');
        Queue::assertPushed(DeleteProjectJob::class, fn (DeleteProjectJob $job): bool => $job->applicationId === $id);
    }

    public function test_generate_key_with_a_domain_reuses_the_domain_step_project(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $this->fakeEngineDeploys('site1');

        // Engine: core/app/Http/Controllers/User/GitController.php:445 -> GitController::deployKey (200 for an existing key)
        Http::fake([
            'engine.example.com/api/projects/site1/git/deploy-key' => Http::response($this->engineKey(), 200),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:527 (Generate key with the domain step's project)
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingDeployFromGitModal.vue:351 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson('/api/projects/deploy-key', $this->deployKeyBody($application->id, 'ssh://git@git.example.org:2222/acme/site.git'))
            ->assertOk()
            ->assertJsonPath('data.project.id', $application->id)
            ->assertJsonPath('data.deploy_key.public_key', self::KEY);

        // No second project; the self-hosted forge is pinned with its port.
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/site1/git/deploy-key')
            && ($request['host'] ?? null) === 'git.example.org:2222');
        $this->assertSame(1, Application::query()->count());
    }

    public function test_generate_key_takes_a_scp_address_with_an_absolute_path(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $this->fakeEngineDeploys('site1');

        // Engine: core/app/Http/Controllers/User/GitController.php:445 -> GitController::deployKey (200 for an existing key)
        Http::fake([
            'engine.example.com/api/projects/site1/git/deploy-key' => Http::response($this->engineKey(), 200),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:527 (Generate key with an scp address whose path is absolute)
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingDeployFromGitModal.vue:149 (data.deploy_key.public_key)
        $this->actingAs($user)
            ->postJson('/api/projects/deploy-key', $this->deployKeyBody($application->id, 'git@git.example.org:/srv/git/site.git'))
            ->assertOk()
            ->assertJsonPath('data.deploy_key.public_key', self::KEY);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/site1/git/deploy-key')
            && ($request['host'] ?? null) === 'git.example.org');
    }

    public function test_generate_key_refuses_an_https_url_before_creating_anything(): void
    {
        $this->configureEngine();
        $user = User::factory()->create();

        Http::fake();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:527 (an HTTPS URL never reaches Generate key)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson('/api/projects/deploy-key', $this->deployKeyBody(null, 'https://github.com/acme/site.git'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['repo_url']);

        Http::assertNothingSent();
    }

    public function test_generate_key_refuses_a_project_that_already_has_a_git_source(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);
        $this->fakeEngineDeploys('site1');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:527 (a project that already has a repository)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson('/api/projects/deploy-key', $this->deployKeyBody($application->id))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['domain_id']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/git/deploy-key'));
    }

    public function test_generate_key_refuses_a_project_with_a_git_install(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
        $this->fakeEngineDeploys('site1', [$this->engineDeploy(['source' => 'git', 'status' => 'success'])]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:527 (a project that already deployed from git)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson('/api/projects/deploy-key', $this->deployKeyBody($application->id))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['domain_id']);
    }

    public function test_env_example_is_read_from_the_checkout(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);

        // Engine: core/app/Http/Controllers/User/FileController.php:708 -> files/download (the checkout root is `project/`)
        Http::fake([
            'engine.example.com/api/projects/site1/files/download*' => Http::response("# app\nAPP_ENV=production\nDB_HOST=\nexport API_KEY=\"abc\"\nnot a variable\n", 200),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:545 (GET /instances/{id}/git/env-example)
        // CA reads: src/frontend/client-area/src/views/onboarding/env-vars.ts:60 (data.has_example, data.variables[].key / value; the shape of preview-env-example)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/git/env-example")
            ->assertOk()
            ->assertExactJson(['data' => [
                'has_example' => true,
                'variables' => [
                    ['key' => 'APP_ENV', 'value' => ''],
                    ['key' => 'DB_HOST', 'value' => ''],
                    ['key' => 'API_KEY', 'value' => ''],
                ],
            ]]);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'files/download')
            && ($request->data()['path'] ?? null) === 'project/.env.example'
            || str_contains($request->url(), 'path=project%2F.env.example'));
    }

    public function test_env_example_reports_a_missing_file_as_no_example(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);

        // Engine: core/app/Http/Controllers/User/FileController.php:708 -> files/download (404 for a missing file)
        Http::fake([
            'engine.example.com/api/projects/site1/files/download*' => Http::response(['message' => 'File not found.'], 404),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:545 (the env step tolerates has_example:false)
        // CA reads: src/frontend/client-area/src/views/onboarding/env-vars.ts:60 (the response keys the step reads)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/git/env-example")
            ->assertOk()
            ->assertExactJson(['data' => ['has_example' => false, 'variables' => []]]);
    }

    public function test_deploy_on_the_connected_branch_rebuilds_and_follows_it_as_an_installation(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);
        $this->fakeEngineDeploys('site1');
        Queue::fake();

        // Engine: core/app/Http/Controllers/UserController.php:1302 -> show (the mirror sync before the checks)
        Http::fake([
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['details' => [
                'template' => 'dind',
                'git_repo' => 'ssh://git@github.com/acme/site.git',
                'git_branch' => 'main',
            ]])]),
            // Engine: core/app/Http/Controllers/UserController.php:750 -> UserController::rebuild (202 + Task)
            'engine.example.com/api/projects/site1/rebuild' => Http::response(['data' => ['id' => 71, 'status' => 'queued']], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (POST /instances/{id}/git/deploy)
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (data, then the progress modal waits for installation_*)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", ['branch' => 'main'])
            ->assertOk()
            ->assertJsonPath('data.id', $application->id);

        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/site1/rebuild'));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/git/change-branch'));
        Queue::assertPushed(WatchDeployJob::class, fn (WatchDeployJob $job): bool => $job->applicationId === $application->id
            && $job->taskId === 71
            && $job->sourceType === 'git'
            && $job->finishedType === 'user.instance.installation_finished'
            && $job->failedType === 'user.instance.installation_failed');
    }

    public function test_deploy_on_another_branch_changes_the_branch_and_follows_it_as_an_installation(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);
        $this->fakeEngineDeploys('site1');
        Queue::fake();

        // Engine: core/app/Http/Controllers/UserController.php:1302 -> show (the mirror sync before the checks)
        Http::fake([
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['details' => [
                'template' => 'dind',
                'git_repo' => 'ssh://git@github.com/acme/site.git',
                'git_branch' => 'main',
            ]])]),
            // Engine: core/app/Http/Controllers/User/GitController.php:162 -> GitController::commits (the branch is on the remote)
            'engine.example.com/api/projects/site1/git/commits*' => Http::response(['data' => [['hash' => str_repeat('a', 40), 'message' => 'Initial']]]),
            // Engine: core/app/Http/Controllers/UserController.php -> rebuild (202 + Task); the welcome files must be excluded before change-branch
            'engine.example.com/api/projects/site1/rebuild' => Http::response(['data' => ['id' => 71, 'status' => 'queued']], 202),
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> tasks show
            'engine.example.com/api/tasks/71*' => Http::response(['data' => ['id' => 71, 'status' => 'completed']]),
            // Engine: core/app/Http/Controllers/User/GitController.php:252 -> GitController::changeBranch (202 + Task on a deploy-managed checkout)
            'engine.example.com/api/projects/site1/git/change-branch' => Http::response(['data' => ['id' => 72, 'status' => 'queued']], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (the env step's branch choice after branch_missing)
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", ['branch' => 'master'])
            ->assertOk()
            ->assertJsonPath('data.id', $application->id);

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/site1/git/change-branch')
            && $request['branch'] === 'master');
        // The rebuild runs and finishes before the branch switch (the Engine refuses change-branch on a dirty checkout).
        $urls = Http::recorded()->map(fn ($pair) => $pair[0]->url())->values()->all();
        $order = array_values(array_filter($urls, fn (string $u): bool => str_ends_with($u, '/site1/rebuild')
            || str_contains($u, '/tasks/71')
            || str_ends_with($u, '/git/change-branch')));
        $this->assertTrue(str_ends_with($order[0], '/site1/rebuild'));
        $this->assertTrue(str_ends_with((string) end($order), '/git/change-branch'));
        Queue::assertPushed(WatchDeployJob::class, fn (WatchDeployJob $job): bool => $job->taskId === 72
            && $job->sourceType === 'git'
            && $job->finishedType === 'user.instance.installation_finished'
            && $job->failedType === 'user.instance.installation_failed');
    }

    public function test_deploy_on_a_branch_the_repository_does_not_have_is_refused_before_the_settle_rebuild(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);
        $this->fakeEngineDeploys('site1');
        Queue::fake();

        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:1302 -> show (the mirror sync before the checks)
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['details' => [
                'template' => 'dind',
                'git_repo' => 'ssh://git@github.com/acme/site.git',
                'git_branch' => 'main',
            ]])]),
            // Engine: core/app/Http/Controllers/User/GitController.php:162 -> GitController::commits (422 git_branch_not_found, WorkTree.php:1439)
            'engine.example.com/api/projects/site1/git/commits*' => Http::response([
                'message' => "The repository has no branch 'no-such-branch'.",
                'errors' => ['git' => ["The repository has no branch 'no-such-branch'."]],
                'problems' => [['field' => 'git', 'code' => 'git_branch_not_found', 'message' => "The repository has no branch 'no-such-branch'."]],
            ], 422),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (the env step's branch choice)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", ['branch' => 'no-such-branch'])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:540 (the step shows `errors.branch`)
            ->assertJsonPath('errors.branch.0', sprintf(GitService::BRANCH_NOT_FOUND, 'no-such-branch'));

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/site1/rebuild')
            || str_ends_with($request->url(), '/git/change-branch'));
        Queue::assertNothingPushed();

        // The deploy lock is released: the corrected branch is accepted at once.
        $this->assertTrue(Cache::lock(OnboardingDeployService::deployLockKey($application->id), 10)->get());
    }

    public function test_a_retry_with_another_branch_switches_it_even_when_a_git_deploy_is_recorded(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);
        // The settle rebuild of an earlier attempt is recorded as a successful git deploy.
        $this->fakeEngineDeploys('site1', [$this->engineDeploy()]);
        Queue::fake();

        // Engine: core/app/Http/Controllers/UserController.php:1245-1250 -> show (the mirror sync before the checks)
        Http::fake([
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['details' => [
                'template' => 'dind',
                'git_repo' => 'ssh://git@github.com/acme/site.git',
                'git_branch' => 'main',
            ]])]),
            // Engine: core/app/Http/Controllers/User/GitController.php:252-257 -> GitController::changeBranch (202 + TaskResource, queuedOrDone :492)
            'engine.example.com/api/projects/site1/git/change-branch' => Http::response(['data' => ['id' => 73, 'status' => 'queued']], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (`Api.post('/instances/{id}/git/deploy', {branch, env_vars})`; a retry re-sends it through progressTryAgain :656-658)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", ['branch' => 'master'])
            ->assertOk();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/site1/git/change-branch') && $request['branch'] === 'master');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/site1/rebuild'));
        Queue::assertPushed(WatchDeployJob::class, fn (WatchDeployJob $job): bool => $job->taskId === 73);
    }

    public function test_deploy_stores_the_env_vars_merged_with_the_existing_ones_before_the_task(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);
        $this->fakeEngineDeploys('site1');
        Queue::fake();

        // Engine: core/app/Http/Controllers/UserController.php:1302 -> show (the mirror sync before the checks)
        Http::fake([
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['details' => [
                'template' => 'dind',
                'git_repo' => 'ssh://git@github.com/acme/site.git',
                'git_branch' => 'main',
            ]])]),
            // Engine: core/app/Http/Controllers/User/EnvVarsController.php:49 -> index (reveal=1)
            'engine.example.com/api/projects/site1/env-vars*' => Http::sequence()
                ->push(['data' => ['vars' => [['key' => 'KEEP', 'value' => 'me', 'masked' => false]], 'applied_keys' => []]])
                // Engine: core/app/Http/Controllers/User/EnvVarsController.php:122 -> update (apply none: 200)
                ->push(['data' => ['vars' => []]]),
            'engine.example.com/api/projects/site1/rebuild' => Http::response(['data' => ['id' => 73, 'status' => 'queued']], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (`{env_vars, branch}` of the env step)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", [
                'branch' => 'main',
                'env_vars' => ['APP_ENV' => 'production'],
            ])
            ->assertOk();

        $urls = [];
        foreach (Http::recorded() as [$request]) {
            $urls[] = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
        }
        $put = array_search('PUT /api/projects/site1/env-vars', $urls, true);
        $rebuild = array_search('POST /api/projects/site1/rebuild', $urls, true);
        $this->assertNotFalse($put);
        $this->assertNotFalse($rebuild);
        $this->assertLessThan($rebuild, $put, 'The env vars must be stored before the task starts.');

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/site1/env-vars')
            && $request['env_vars'] === ['KEEP' => 'me', 'APP_ENV' => 'production']
            && $request['apply'] === 'none');
    }

    public function test_deploy_refuses_an_env_var_name_the_engine_sets_itself_before_storing_anything(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);
        Queue::fake();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (the SSH deploy sends `{branch, env_vars}` of the env step)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", [
                'branch' => 'main',
                'env_vars' => ['PATH' => '/evil'],
            ])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:50 (errors group loop)
            ->assertJsonPath('errors.env_vars.0', 'PATH is a name the Engine sets itself for the application, so a project cannot set it. Remove it or choose another name.');

        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        Queue::assertNothingPushed();
    }

    public function test_a_repeated_deploy_returns_the_project_without_starting_another_task(): void
    {
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (a git install is running)
        $this->fakeEngineDeploys('site1', [$this->engineDeploy(['source' => 'git', 'status' => 'running'])]);
        Queue::fake();

        // Engine: core/app/Http/Controllers/UserController.php:1302 -> show (the mirror sync before the checks)
        Http::fake([
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['details' => [
                'template' => 'dind',
                'git_repo' => 'ssh://git@github.com/acme/site.git',
                'git_branch' => 'main',
            ]])]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (a double click on the deploy button)
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", ['branch' => 'main', 'env_vars' => ['A' => 'b']])
            ->assertOk()
            ->assertJsonPath('data.id', $application->id);

        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        Queue::assertNotPushed(WatchDeployJob::class);
    }

    public function test_a_deploy_of_the_branch_already_deployed_is_refused_instead_of_answering_a_no_op(): void
    {
        // Once the git install ended, the same branch is deployed again by the redeploy.
        $user = User::factory()->create();
        $application = $this->connectedApplication($user);
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (the git install succeeded)
        $this->fakeEngineDeploys('site1', [$this->engineDeploy(['source' => 'git', 'status' => 'success'])]);
        Queue::fake();

        // Engine: core/app/Http/Controllers/UserController.php:1302 -> show (the mirror sync before the checks)
        Http::fake([
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['details' => [
                'template' => 'dind',
                'git_repo' => 'ssh://git@github.com/acme/site.git',
                'git_branch' => 'main',
            ]])]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (POST /instances/{id}/git/deploy)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", ['branch' => 'main'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:540 (the response keys the step reads)
            ->assertJsonPath('errors.branch', ['This branch is already deployed. Redeploy the project to deploy it again.']);

        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        Queue::assertNotPushed(WatchDeployJob::class);
    }

    public function test_deploy_refuses_a_project_that_is_not_connected(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $this->fakeEngineDeploys('site1');
        Queue::fake();

        // Engine: core/app/Http/Controllers/UserController.php:1302 -> show (the mirror sync before the checks)
        Http::fake([
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1', ['details' => ['template' => 'dind']])]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (deploy before the connect succeeded)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:540 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", ['branch' => 'main'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['deploy']);

        Queue::assertNotPushed(WatchDeployJob::class);
    }

    public function test_deploy_refuses_a_classic_project(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        Queue::fake();

        // Engine: core/app/Http/Controllers/UserController.php:1302 -> show (the mirror sync before the checks)
        Http::fake([
            'engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1')]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:551 (a classic project has no container deploy)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:540 (the response keys the step reads)
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/git/deploy", ['branch' => 'main'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['deploy']);
    }
}
