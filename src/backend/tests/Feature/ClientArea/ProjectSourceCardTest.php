<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Events\EngineProjectsSynced;
use PanelAlpha\ClientArea\Jobs\Application\RefreshProjectSourceJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ProjectSourceDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Source card of a deployed (git/files) project on its General page
 * (old `InstanceSourceResource`, packages/api/app/Http/Resources/
 * InstanceSourceResource.php). The CA shows the stack label
 * (`details.detected_stack.label`), the database container
 * (`source.database`) and the last deploy (`source.last_deploy`)
 * – FilesSourceInfoCard.vue:101-134, GitSourceInfoCard.vue – and an empty
 * card without them. The project answer reads them from the cache a queued
 * refresh fills; it never calls the Engine itself.
 */
final class ProjectSourceCardTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function containerDetails(array $overrides = []): array
    {
        // Engine: core/resources/platforms/node.yaml:24 (the recipe label of a plain Node project is "Node")
        return array_merge(['template' => 'dind', 'deploy_label' => 'Node'], $overrides);
    }

    private function fakeContainers(): void
    {
        // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'project-app', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
            ['name' => 'site1-db-1', 'service' => 'db', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'mariadb:11.4', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
        ]])]);
    }

    public function test_a_first_view_queues_the_refresh_and_shows_the_defaults(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingChooseBackupModal.vue:80 (the card's defaults until the refresh ran)
        $project->assertJsonPath('data.source.type', 'files');
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:56
        $project->assertJsonPath('data.source.last_deploy', null);
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/containers') || str_contains($request->url(), '/deploys'));
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%RefreshProjectSourceJob%')->count());
    }

    public function test_after_the_refresh_a_files_project_shows_its_stack_database_and_last_deploy(): void
    {
        $this->fakeContainers();
        $this->fakeEngineDeploys('site1', [
            $this->engineDeploy(['status' => 'partial', 'source' => 'archive', 'finished_at' => 1791973000]),
            $this->engineDeploy(['id' => '20261013-101500-a1b2c3', 'status' => 'failed', 'source' => 'archive', 'started_at' => 1791880000, 'finished_at' => 1791880100]),
        ]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);

        RefreshProjectSourceJob::dispatchSync($application->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/entities/project/project-limits-form.ts:10 (details.detected_stack.label)
        $project->assertJsonPath('data.details.detected_stack.label', 'Node.js');
        // CA reads: src/frontend/client-area/src/views/projects/project/general/cards/GitSourceInfoCard.vue:18 (source.database)
        $project->assertJsonPath('data.source.database', ['present' => true, 'label' => 'MariaDB 11.4']);
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:56 (a partial deploy is a finished one)
        $project->assertJsonPath('data.source.last_deploy.status', 'finished');
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:113 (`canSubmit` -> `source.last_deploy`)
        $project->assertJsonPath('data.source.last_deploy.waiting_for_files', false);
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:56 (source.last_deploy.finished_at)
        $project->assertJsonPath('data.source.last_deploy.finished_at', '2026-10-14T10:16:40+00:00');
        $this->assertTrue(Cache::has(ProjectSourceDetails::cacheKey($application)));
    }

    public function test_a_files_project_still_waiting_for_its_files_is_marked_in_the_project_answer(): void
    {
        // A files project the panel created and left before uploading: the
        // Engine's create deploy runs as a task and stays `running` until the
        // archive arrives, so the CA's Upload new version dialog must upload
        // instead of waiting for its end.
        $this->fakeContainers();
        $this->fakeEngineDeploys('site1', [
            $this->engineDeploy(['status' => 'running', 'finished_at' => null, 'kind' => 'install', 'source' => 'template']),
        ]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);
        $application->forceFill(['onboarding_files_at' => now()])->save();

        RefreshProjectSourceJob::dispatchSync($application->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:56 (`canSubmit` -> `source.last_deploy`)
        $project->assertJsonPath('data.source.last_deploy.status', 'running');
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:113 (`canSubmit` -> `source.last_deploy`)
        $project->assertJsonPath('data.source.last_deploy.waiting_for_files', true);
    }

    public function test_stale_facts_are_shown_while_a_refresh_is_queued(): void
    {
        $this->fakeContainers();
        $this->fakeEngineDeploys('site1', [$this->engineDeploy(['source' => 'archive'])]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);
        RefreshProjectSourceJob::dispatchSync($application->id);

        // Fresh: shown, nothing queued.
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $fresh = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/views/projects/project/general/cards/GitSourceInfoCard.vue:18 (source.database)
        $fresh->assertJsonPath('data.source.database.label', 'MariaDB 11.4');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%RefreshProjectSourceJob%')->count());

        // Stale: still shown, and a refresh is queued.
        $this->travel(ProjectSourceDetails::FRESH_SECONDS + 1)->seconds();
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $stale = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/views/projects/project/general/cards/GitSourceInfoCard.vue:18 (source.database)
        $stale->assertJsonPath('data.source.database.label', 'MariaDB 11.4');
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%RefreshProjectSourceJob%')->count());
    }

    public function test_without_a_recipe_label_the_stack_is_the_application_image(): void
    {
        $this->fakeContainers();
        $this->fakeEngineDeploys('site1', []);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails(['deploy_label' => null])]);

        RefreshProjectSourceJob::dispatchSync($application->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/entities/project/project-limits-form.ts:10 (details.detected_stack.label)
        $project->assertJsonPath('data.details.detected_stack.label', 'project-app');
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:56 (nothing deployed: no "Deployed")
        $project->assertJsonPath('data.source.last_deploy', null);
    }

    public function test_the_refresh_keeps_the_stack_name_and_version_apart(): void
    {
        // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'docker.n8n.io/n8nio/n8n:1.64.0', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
        ]])]);
        $this->fakeEngineDeploys('site1', []);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails(['deploy_label' => null])]);

        RefreshProjectSourceJob::dispatchSync($application->id);

        $cached = Cache::get(ProjectSourceDetails::cacheKey($application));
        $this->assertSame('n8n', $cached['facts']['name']);
        $this->assertSame('1.64.0', $cached['facts']['version']);
        $this->assertSame('n8n 1.64.0', $cached['facts']['label']);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:82 (details.detected_stack, new: name and version)
        $project->assertJsonPath('data.details.detected_stack.name', 'n8n');
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingStandardFormModal.vue:294 (details.detected_stack, new: name and version)
        $project->assertJsonPath('data.details.detected_stack.version', '1.64.0');
    }

    public function test_facts_cached_before_the_name_and_version_give_null_for_both(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);
        Cache::put(ProjectSourceDetails::cacheKey($application), ['facts' => ['label' => 'Node.js', 'services' => [], 'database' => ['present' => false, 'label' => null], 'last_deploy' => null], 'refreshed_at' => now()->getTimestamp()], 60);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/entities/project/project-limits-form.ts:10 (details.detected_stack.label)
        $project->assertJsonPath('data.details.detected_stack.label', 'Node.js');
        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:82 (details.detected_stack, new: name and version)
        $project->assertJsonPath('data.details.detected_stack.name', null);
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingStandardFormModal.vue:294 (details.detected_stack, new: name and version)
        $project->assertJsonPath('data.details.detected_stack.version', null);
    }

    public function test_the_engine_recipe_label_node_is_shown_as_node_js(): void
    {
        $this->fakeContainers();
        $this->fakeEngineDeploys('site1', []);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);

        RefreshProjectSourceJob::dispatchSync($application->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/entities/project/project-limits-form.ts:10 (details.detected_stack.label)
        $project->assertJsonPath('data.details.detected_stack.label', 'Node.js');
    }

    public function test_a_recipe_name_wins_over_the_runtime_and_the_cache_carries_the_runtime(): void
    {
        // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'node:22-bookworm-slim', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
        ]])]);
        $this->fakeEngineDeploys('site1', []);
        $user = User::factory()->create();
        // Engine: core/app/System/Project/Dind/AppHealth.php:954 (deploy_runtime)
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails(['deploy_label' => 'TanStack Start', 'deploy_runtime' => 'node'])]);

        RefreshProjectSourceJob::dispatchSync($application->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/entities/project/project-limits-form.ts:10 (details.detected_stack)
        $project->assertJsonPath('data.details.detected_stack.label', 'TanStack Start');
        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:82 (details.detected_stack)
        $project->assertJsonPath('data.details.detected_stack.name', 'TanStack Start');
        // The tag is the Node.js base image's, not TanStack Start's version.
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingStandardFormModal.vue:294 (details.detected_stack)
        $project->assertJsonPath('data.details.detected_stack.version', null);
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingInstallationInProgressModal.vue:232 (details.detected_stack)
        $project->assertJsonPath('data.details.detected_stack.runtime', 'node');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function imageNameProvider(): array
    {
        return [
            'node' => ['node:22', 'Node.js', 'Node.js 22'],
            'python' => ['python:3.12', 'Python', 'Python 3.12'],
            'php' => ['php:8.3', 'PHP', 'PHP 8.3'],
            'golang' => ['golang:1.23', 'Go', 'Go 1.23'],
            'ruby' => ['ruby:3.3', 'Ruby', 'Ruby 3.3'],
            'rust' => ['rust:1.80', 'Rust', 'Rust 1.80'],
            'nginx' => ['nginx:1.27', 'Nginx', 'Nginx 1.27'],
            'unmapped image' => ['n8nio/n8n:1.64.0', 'n8n', 'n8n 1.64.0'],
        ];
    }

    #[DataProvider('imageNameProvider')]
    public function test_without_a_recipe_label_the_image_name_is_shown_as_a_display_name(string $image, string $name, string $label): void
    {
        // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => $image, 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
        ]])]);
        $application = $this->syncedApplication(User::factory()->create(), 'site1', ['details' => $this->containerDetails(['deploy_label' => null])]);

        $stack = app(\PanelAlpha\ClientArea\Projects\StackDetector::class)->detect($application);

        $this->assertSame($name, $stack['name']);
        $this->assertSame($label, $stack['label']);
    }

    public function test_a_recipe_named_like_its_image_keeps_the_image_version(): void
    {
        // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'n8nio/n8n:1.64.0', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
        ]])]);
        $application = $this->syncedApplication(User::factory()->create(), 'site1', ['details' => $this->containerDetails(['deploy_label' => 'n8n'])]);

        $stack = app(\PanelAlpha\ClientArea\Projects\StackDetector::class)->detect($application);

        $this->assertSame('n8n', $stack['name']);
        $this->assertSame('1.64.0', $stack['version']);
    }

    public function test_the_runtime_is_the_image_name_without_a_deploy_runtime_and_null_for_wordpress(): void
    {
        // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'node:22', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
        ]])]);
        $application = $this->syncedApplication(User::factory()->create(), 'site1', ['details' => $this->containerDetails(['deploy_label' => 'Express'])]);
        $detector = app(\PanelAlpha\ClientArea\Projects\StackDetector::class);

        $this->assertSame('node', $detector->detect($application)['runtime']);

        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();
        $this->assertNull($detector->detect($application)['runtime']);
    }

    public function test_a_known_repository_keeps_its_name_without_a_recipe_label(): void
    {
        // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index
        Http::fake(['engine.example.com/api/projects/site1/containers' => Http::response(['data' => [
            ['name' => 'site1-app-1', 'service' => 'app', 'status' => 'running', 'status_text' => 'Up 2 hours', 'health' => null, 'image' => 'node:22', 'created_at' => '2026-11-20T10:00:00Z', 'exit_code' => 0],
        ]])]);
        $application = $this->syncedApplication(User::factory()->create(), 'site1', ['details' => $this->containerDetails(['deploy_label' => null, 'git_repo' => 'https://github.com/chatwoot/chatwoot.git'])]);

        $stack = app(\PanelAlpha\ClientArea\Projects\StackDetector::class)->detect($application);

        $this->assertSame('Chatwoot', $stack['name']);
    }

    public function test_the_refresh_returns_the_stack_it_stored(): void
    {
        $this->fakeContainers();
        $this->fakeEngineDeploys('site1', []);
        $application = $this->syncedApplication(User::factory()->create(), 'site1', ['details' => $this->containerDetails()]);

        $stack = app(ProjectSourceDetails::class)->refresh($application);

        $cached = Cache::get(ProjectSourceDetails::cacheKey($application));
        $this->assertSame($cached['facts']['label'], $stack['label']);
        $this->assertSame('Node.js', $stack['label']);
    }

    /**
     * @return array<string, array{callable}>
     */
    public static function failedReadProvider(): array
    {
        return [
            'connection error' => [static fn () => Http::failedConnection()],
            // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index (an unhandled error answers 500)
            'engine 5xx' => [static fn () => Http::response(['message' => 'Server Error'], 500)],
        ];
    }

    #[DataProvider('failedReadProvider')]
    public function test_keeping_refresh_leaves_the_cache_alone_when_the_containers_cannot_be_read(callable $failure): void
    {
        $application = $this->syncedApplication(User::factory()->create(), 'site1', ['details' => $this->containerDetails()]);
        $entry = ['facts' => ['label' => 'Good 1', 'name' => 'Good', 'version' => '1', 'services' => [], 'database' => ['present' => false, 'label' => null], 'last_deploy' => null], 'refreshed_at' => 1000];
        Cache::put(ProjectSourceDetails::cacheKey($application), $entry, ProjectSourceDetails::KEEP_SECONDS);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index (the read fails)
            'engine.example.com/api/projects/site1/containers' => $failure(),
        ]);

        $stack = app(ProjectSourceDetails::class)->refresh($application, true);

        $this->assertSame('repo_infer', $stack['source']);
        $this->assertSame($entry, Cache::get(ProjectSourceDetails::cacheKey($application)));
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/deploys'));
    }

    public function test_keeping_refresh_replaces_the_cache_when_the_containers_answer(): void
    {
        $this->fakeContainers();
        $this->fakeEngineDeploys('site1', []);
        $application = $this->syncedApplication(User::factory()->create(), 'site1', ['details' => $this->containerDetails()]);
        Cache::put(ProjectSourceDetails::cacheKey($application), ['facts' => ['label' => 'Old'], 'refreshed_at' => 1000], ProjectSourceDetails::KEEP_SECONDS);

        app(ProjectSourceDetails::class)->refresh($application, true);

        $cached = Cache::get(ProjectSourceDetails::cacheKey($application));
        $this->assertSame('Node.js', $cached['facts']['label']);
        $this->assertSame('project-app', $cached['facts']['runtime']);
    }

    public function test_the_default_refresh_still_stores_fallback_facts_when_the_read_fails(): void
    {
        $application = $this->syncedApplication(User::factory()->create(), 'site1', ['details' => $this->containerDetails(['deploy_label' => null])]);
        Cache::put(ProjectSourceDetails::cacheKey($application), ['facts' => ['label' => 'Good 1'], 'refreshed_at' => 1000], ProjectSourceDetails::KEEP_SECONDS);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ContainerController.php:84 -> index (the read fails)
            'engine.example.com/api/projects/site1/containers' => Http::response(['message' => 'Server Error'], 500),
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (unreachable)
            'engine.example.com/api/projects/site1/deploys' => Http::response(['message' => 'Server Error'], 500),
        ]);

        app(ProjectSourceDetails::class)->refresh($application);

        $cached = Cache::get(ProjectSourceDetails::cacheKey($application));
        $this->assertSame('Docker (files)', $cached['facts']['label']);
    }

    public function test_an_engine_failure_keeps_the_card_defaults(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ContainerController.php:47 -> index (the Engine cannot be reached)
            'engine.example.com/api/projects/site1/containers' => Http::response(['message' => 'Server Error'], 500),
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (unreachable)
            'engine.example.com/api/projects/site1/deploys' => Http::response(['message' => 'Server Error'], 500),
        ]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails(['deploy_label' => null])]);

        RefreshProjectSourceJob::dispatchSync($application->id);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/general/cards/GitSourceInfoCard.vue:18 (source.database)
        $project->assertJsonPath('data.source.database', ['present' => false, 'label' => null]);
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:56 (source.last_deploy)
        $project->assertJsonPath('data.source.last_deploy', null);
        // CA reads: src/frontend/client-area/src/entities/project/project-limits-form.ts:10 (details.detected_stack.label)
        $project->assertJsonPath('data.details.detected_stack.label', 'Docker (files)');
    }

    public function test_a_cached_running_deploy_is_shown_only_while_the_facts_are_trusted(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);
        $key = ProjectSourceDetails::cacheKey($application);
        $facts = [
            'label' => 'Node.js',
            'services' => [],
            'database' => ['present' => false, 'label' => null],
            'last_deploy' => ['status' => 'running', 'finished_at' => null, 'waiting_for_files' => false],
        ];
        Http::fake();

        // Within the trust window the running deploy is shown and nothing is queued.
        Cache::put($key, ['facts' => $facts, 'refreshed_at' => now()->getTimestamp()], ProjectSourceDetails::KEEP_SECONDS);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $fresh = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:56 (source.last_deploy)
        $fresh->assertJsonPath('data.source.last_deploy.status', 'running');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%RefreshProjectSourceJob%')->count());

        // A deploy the refresh can no longer confirm is not served as running:
        // the Upload new version dialog must not wait for a deploy that ended.
        Cache::put($key, [
            'facts' => $facts,
            'refreshed_at' => now()->getTimestamp() - ProjectSourceDetails::RUNNING_TRUST_SECONDS - 1,
        ], ProjectSourceDetails::KEEP_SECONDS);
        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $stale = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:56 (`canSubmitUpload`)
        $stale->assertJsonPath('data.source.last_deploy', null);
        // CA reads: src/frontend/client-area/src/entities/project/project-limits-form.ts:10 (details.detected_stack.label)
        $stale->assertJsonPath('data.details.detected_stack.label', 'Node.js');
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%RefreshProjectSourceJob%')->count());
    }

    public function test_a_files_project_waiting_for_its_archive_keeps_its_running_state(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);
        Http::fake();
        Cache::put(ProjectSourceDetails::cacheKey($application), [
            'facts' => [
                'label' => 'Node.js',
                'services' => [],
                'database' => ['present' => false, 'label' => null],
                'last_deploy' => ['status' => 'running', 'finished_at' => null, 'waiting_for_files' => true],
            ],
            'refreshed_at' => now()->getTimestamp() - ProjectSourceDetails::RUNNING_TRUST_SECONDS - 1,
        ], ProjectSourceDetails::KEEP_SECONDS);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:56 (source.last_deploy)
        $project->assertJsonPath('data.source.last_deploy.status', 'running');
        // CA reads: src/frontend/client-area/src/views/projects/project/general/files-upload-version.ts:113 (`canSubmitUpload`)
        $project->assertJsonPath('data.source.last_deploy.waiting_for_files', true);
    }

    public function test_the_list_never_carries_the_source_card_facts(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);
        Cache::put(ProjectSourceDetails::cacheKey($application), ['facts' => ['label' => 'Node.js', 'services' => [], 'database' => ['present' => true, 'label' => 'MySQL 8'], 'last_deploy' => null], 'refreshed_at' => now()->getTimestamp()], 60);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $list = $this->actingAs($user)->getJson('/api/projects')->assertOk();

        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:189 (the list item keeps the card's defaults)
        $list->assertJsonPath('data.0.source.database.present', false);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%RefreshProjectSourceJob%')->count());
    }

    public function test_a_classic_site_without_git_has_no_source_card(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => []]);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/onboarding/env-vars.ts:116 (hasGitSource/hasFilesSource need a source)
        $project->assertJsonPath('data.source', null);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%RefreshProjectSourceJob%')->count());
    }

    public function test_a_checkout_connected_with_a_deploy_key_shows_the_branch_of_its_engine_source(): void
    {
        $user = User::factory()->create();
        // Engine: core/app/Lib/Project/Create/ProjectSourceView.php:33-38 -> a dind checkout's source carries its branch, details no git_branch
        $application = $this->syncedApplication($user, 'site1', [
            'details' => $this->containerDetails(),
            'source' => ['type' => 'git', 'url' => 'ssh://git@git.example.com/acme/app.git', 'branch' => 'main', 'auth' => 'deploy_key', 'rebuild' => 'checkout'],
        ]);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $project = $this->actingAs($user)->getJson('/api/projects/'.$application->id)->assertOk();

        // CA reads: src/frontend/client-area/src/entities/privileges/instance-privilege-methods.ts:135
        $project->assertJsonPath('data.source.type', 'git');
        // CA reads: src/frontend/client-area/src/views/projects/project/general/source-info.ts:39
        $project->assertJsonPath('data.source.branch', 'main');
    }

    public function test_a_gone_project_refresh_does_nothing(): void
    {
        Http::fake();

        RefreshProjectSourceJob::dispatchSync(999);

        Http::assertNothingSent();
        $this->assertFalse(Cache::has(ProjectSourceDetails::cacheKey(new Application(['id' => 999]))));
    }

    public function test_a_sync_queues_the_refresh_of_a_deployed_project_without_a_cache_entry(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);
        Http::fake();
        $this->assertSame(0, $this->queuedSourceRefreshes());

        EngineProjectsSynced::dispatch((int) $application->engine_id);

        $this->assertSame(1, $this->queuedSourceRefreshes());
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/containers') || str_contains($request->url(), '/deploys'));
    }

    public function test_a_sync_leaves_cached_deployed_projects_wordpress_and_classic_sites_alone(): void
    {
        $user = User::factory()->create();
        $deployed = $this->syncedApplication($user, 'site1', ['details' => $this->containerDetails()]);
        Cache::put(ProjectSourceDetails::cacheKey($deployed), ['facts' => [], 'refreshed_at' => now()->getTimestamp()], ProjectSourceDetails::KEEP_SECONDS);
        foreach ([Application::TYPE_WORDPRESS => 'wpsite', Application::TYPE_CUSTOM => 'classic'] as $type => $username) {
            Application::query()->create([
                'engine_id' => $deployed->engine_id,
                'engine_username' => $username,
                'name' => $username,
                'domain' => $username.'.example.com',
                'status' => 'active',
                'type' => $type,
            ]);
        }
        Http::fake();

        EngineProjectsSynced::dispatch((int) $deployed->engine_id);

        $this->assertSame(0, $this->queuedSourceRefreshes());
    }

    private function queuedSourceRefreshes(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%RefreshProjectSourceJob%')->count();
    }
}
