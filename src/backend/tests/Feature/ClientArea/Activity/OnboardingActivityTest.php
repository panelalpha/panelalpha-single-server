<?php

namespace Tests\Feature\ClientArea\Activity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The onboarding's routes name no project, yet their entries are about the one
 * they make or fill, so the project's log says how it came to be.
 */
final class OnboardingActivityTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->user = User::factory()->create();
        $this->configureEngine();
        $this->fakeHostResolver(['github.com' => [TestNetwork::routable(35)], 'blog.example.org' => [TestNetwork::routable(36)]]);
    }

    public function test_the_domain_step_is_logged_with_the_project_it_makes(): void
    {
        $this->fakeCreate('shop');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        $this->actingAs($this->user)->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => 'shop.example.com'])->assertStatus(202);

        $this->assertSame([['user.service.domain.create', $this->projectId('shop')]], $this->entries());
    }

    public function test_the_import_steps_are_logged_with_their_project(): void
    {
        $this->fakeCreate('blogexampl');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:356
        $id = $this->actingAs($this->user)->postJson('/api/projects/import/domain', ['service_id' => VirtualService::ID, 'url' => 'https://blog.example.org'])->assertOk()->json('data.id');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:376
        $this->actingAs($this->user)->postJson('/api/projects/import/import', [
            'type' => 'plugin', 'service_id' => VirtualService::ID, 'domain_id' => $id, 'url' => 'https://blog.example.org',
            'login_url' => 'https://blog.example.org/wp-login.php', 'username' => 'admin', 'password' => 'Secret-pass-1', 'using_admin_login_credentials' => true,
        ])->assertCreated();

        $this->assertSame([['user.instance.import.create_domain', $id], ['user.instance.import.import_wordpress', $id]], $this->entries());
        $this->assertStringNotContainsString('Secret-pass-1', (string) ActivityLog::query()->get()->toJson());
    }

    public function test_an_uploaded_archive_and_its_deploy_are_logged_with_their_project(): void
    {
        $project = $this->syncedApplication($this->user, 'site1', ['details' => ['template' => 'dind']]);
        $project->forceFill(['onboarding_files_at' => now()])->save();
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:149 -> files/mkdir
            'engine.example.com/api/projects/site1/files/mkdir' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:665 -> files/upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => true]),
            // Engine: core/app/Http/Controllers/UserController.php:931 -> deploy-archive
            'engine.example.com/api/projects/site1/deploy-archive' => Http::response(['data' => ['id' => 7]], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:492
        $path = $this->actingAs($this->user)->call(
            'POST',
            '/api/projects/upload-files?service_id='.VirtualService::ID."&domain_id={$project->id}&filename=site.zip",
            [], [], [], ['CONTENT_TYPE' => 'application/zip'], "PK\x03\x04",
        )->assertOk()->json('remote_filepath');
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        $this->actingAs($this->user)->postJson('/api/projects/deploy', [
            'service_id' => VirtualService::ID, 'domain_id' => $project->id, 'source_type' => 'files', 'remote_filepath' => [$path],
        ])->assertOk();

        $this->assertSame([['user.instance.upload-files', $project->id], ['user.instance.deploy', $project->id]], $this->entries());
    }

    /**
     * Without a domain step the request makes the project too: that is one entry
     * of its own, as from the step.
     */
    public function test_a_git_deploy_that_makes_its_project_logs_both(): void
    {
        $this->fakeCreate('sitegit');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
        $this->actingAs($this->user)->postJson('/api/projects/deploy', [
            'service_id' => VirtualService::ID, 'source_type' => 'git', 'repo_url' => 'https://github.com/example/site.git', 'branch' => 'main',
        ])->assertOk();

        $id = $this->projectId('sitegit');
        $this->assertSame([['user.service.domain.create', $id], ['user.instance.deploy', $id]], $this->entries());
    }

    public function test_a_deploy_key_that_makes_its_project_logs_both(): void
    {
        $this->fakeCreate('sitekey');
        Http::fake([
            // Engine: core/app/Http/Controllers/User/GitController.php:445 -> GitController::deployKey
            'engine.example.com/api/projects/sitekey/git/deploy-key' => Http::response(['data' => ['created' => true, 'public_key' => 'ssh-ed25519 AAAA', 'fingerprint' => 'SHA256:abc', 'hosts' => []]], 201),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:527
        $this->actingAs($this->user)->postJson('/api/projects/deploy-key', ['service_id' => VirtualService::ID, 'repo_url' => 'git@github.com:acme/site.git'])->assertOk();

        $id = $this->projectId('sitekey');
        $this->assertSame([['user.service.domain.create', $id], ['user.instance.deploy_key', $id]], $this->entries());
    }

    public function test_an_install_is_in_the_projects_log(): void
    {
        $project = $this->domainStepProject($this->user, 'shop');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($this->user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID, 'domain_id' => $project->id, 'type' => 'wordpress', 'site_name' => 'Shop',
            'admin_email' => 'owner@example.com', 'admin_username' => 'owner', 'admin_password' => 'Valid-Password1!',
        ])->assertCreated();

        $this->assertSame([['user.instance.install', $project->id]], $this->entries());
        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:48
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/logs/LogsView.vue:530 (`meta`, `data`)
        $this->actingAs($this->user)->getJson("/api/projects/{$project->id}/logs")->assertOk()->assertJsonPath('data.*.action', ['user.instance.install']);
    }

    private function fakeCreate(string $username): void
    {
        $this->fakeEngineDeploys($username);
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll; :300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => $username, 'details' => ['username' => $username, 'domain' => $username.'.example.com', 'action' => 'deploy']]], 202),
        ]);
    }

    private function projectId(string $username): int
    {
        return Application::query()->where('engine_username', $username)->sole()->id;
    }

    /**
     * @return list<array{string, int|null}>
     */
    private function entries(): array
    {
        return array_values(ActivityLog::query()->orderBy('id')->get()->map(static fn (ActivityLog $entry): array => [$entry->action, $entry->application_id])->all());
    }
}
