<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\RunState;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The create wizard asks for the repository only after the Git domain step. A
 * project left there waits for its repository: it does not read as a working
 * site or as deploying, and its source is Git, not files.
 */
final class GitDomainStepWithoutRepositoryTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** The create deploy of an empty container, which the Engine ends `waiting` under its create task. */
    private function waitingDeploy(): array
    {
        return $this->engineDeploy(['status' => 'waiting', 'finished_at' => null, 'kind' => 'install', 'source' => 'template', 'branch' => null, 'commit' => null, 'action' => 'deploy']);
    }

    /**
     * @param  array<string, string>  $body  beside the Git source
     * @param  array<string, mixed>  $project  what the Engine lists of the project afterwards
     */
    private function gitDomainStep(User $user, array $body, array $project = []): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll; :300 -> storeAsync
        // Engine: core/app/Http/Controllers/SystemController.php:71 -> info
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39 -> index
        // Engine: core/app/Http/Controllers/SourceInspectionController.php:190 -> project
        Http::fake([
            'engine.example.com/api/projects/all*' => Http::sequence()
                ->push(['data' => []])
                ->whenEmpty(Http::response(['data' => [$this->engineProject(55, 'shop', [
                    'domain' => 'shop.example.com', 'details' => ['template' => 'dind'], 'app' => ['status' => 'none'], 'source' => ['type' => 'none'],
                    'created_at' => now()->toJSON(), ...$project,
                ])]])),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'shop']], 202),
            'engine.example.com/api/system/info' => Http::response(['data' => []]),
            'engine.example.com/api/projects/shop/deploys' => Http::response(['data' => [$this->waitingDeploy()]]),
            'engine.example.com/api/projects/shop/inspect' => Http::response(['data' => ['application' => ['label' => 'Static', 'runtime' => 'nginx']]]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['source_type' => 'git', ...$body])
            ->assertStatus(202);
        $application = Application::query()->where('engine_username', 'shop')->sole();
        // The next sync mirrors the created project.
        $application->forceFill(['status' => 'active', 'engine_payload' => $this->engineProject(55, 'shop', [
            'domain' => 'shop.example.com', 'details' => ['template' => 'dind'], 'app' => ['status' => 'none'], 'source' => ['type' => 'none'], ...$project,
        ])])->save();

        return $application->refresh();
    }

    public function test_the_project_waits_for_its_repository(): void
    {
        $user = User::factory()->create();
        $application = $this->gitDomainStep($user, ['domain' => 'shop.example.com']);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14
            ->assertJsonPath('data.display_status', RunState::RUNNING_WITH_ERRORS)
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:19
            ->assertJsonPath('data.status_warnings', ['The project is waiting for its repository: nothing was deployed yet. Connect a Git repository to finish the deployment.'])
            // CA reads: src/frontend/client-area/src/entities/privileges/instance-privilege-methods.ts:135 (the Git card, not the Files card)
            ->assertJsonPath('data.source.type', 'git')
            // CA reads: src/frontend/client-area/src/views/projects/project/general/source-info.ts:47
            ->assertJsonPath('data.git_repository.connected', false)
            // CA reads: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
            ->assertJsonPath('data.async_status.installation', null);

        // CA: src/frontend/client-area/src/entities/project/project-source.api.ts:46
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/source")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/general/source-info.ts:127
            ->assertJsonPath('data.last_deploy', null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('endsOfTheWait')]
    public function test_the_wait_ends_with_a_repository_or_a_deploy(array $attributes, array $payload): void
    {
        $user = User::factory()->create();
        $application = $this->gitDomainStep($user, ['domain' => 'shop.example.com']);
        $this->assertTrue($application->waitsForRepository());

        $application->forceFill([...$attributes, 'engine_payload' => array_replace_recursive($application->engine_payload ?? [], $payload)])->save();

        $this->assertFalse($application->refresh()->waitsForRepository());
        $this->assertNotContains(RunState::WAITING_FOR_REPOSITORY, RunState::warnings($application));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function endsOfTheWait(): array
    {
        return [
            'a connected repository' => [['git_source' => 'https://github.com/example/site.git'], []],
            'files put in another way' => [[], ['app' => ['status' => 'live']]],
            'a failed first deploy' => [[], ['app' => ['status' => 'none'], 'details' => ['deployment_status' => 'failed']]],
        ];
    }

    public function test_a_step_that_names_the_repository_does_not_wait(): void
    {
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)]]);
        $application = $this->gitDomainStep(User::factory()->create(), ['domain' => 'shop.example.com', 'repo_url' => 'https://github.com/example/site.git']);

        $this->assertFalse($application->waitsForRepository());
    }

    public function test_an_empty_container_created_elsewhere_reads_as_waiting_for_files_not_deploying(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind'], 'app' => ['status' => 'none']]);
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39 -> index
        // Engine: core/app/Http/Controllers/SourceInspectionController.php:190 -> project
        Http::fake([
            'engine.example.com/api/projects/site1/deploys' => Http::response(['data' => [$this->waitingDeploy()]]),
            'engine.example.com/api/projects/site1/inspect' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/project-source.api.ts:46
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/source")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/general/source-info.ts:136
            ->assertJsonPath('data.last_deploy.waiting_for_files', true);
    }
}
