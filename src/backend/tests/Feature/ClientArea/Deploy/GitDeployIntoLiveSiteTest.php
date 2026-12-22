<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Hosting\HostGuard;
use PanelAlpha\ClientArea\Jobs\Application\ReplaceClassicOnboardingProjectJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\OnboardingDeployService;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A git deploy names a project by `domain_id`. A project filled by a WordPress
 * install, an import or the client's own files keeps the domain step's marker,
 * so the classic replacement would take it for the empty project it replaces
 * and delete it; the deploy is refused before any job or Engine write. A
 * project whose WordPress install failed stays free for the repository.
 */
final class GitDeployIntoLiveSiteTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private const string REPO = 'https://github.com/octocat/Hello-World.git';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->app->instance(HostGuard::class, new class implements HostGuard
        {
            public function assertAllowed(string $host): void {}

            public function allows(string $host): bool
            {
                return true;
            }

            public function validatedAddresses(string $host): array
            {
                return [$host];
            }
        });
    }

    public function test_a_git_deploy_into_an_installed_wordpress_site_is_refused_before_anything_changes(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user, WordPressInstall::FINISHED);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();

        $this->deploy($user, $application)
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:516 (the field's message)
            ->assertJsonPath('errors.domain_id.0', OnboardingDeployService::WORDPRESS_PROJECT);

        $this->assertUntouched($application);
    }

    public function test_a_git_deploy_while_wordpress_is_being_installed_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user, WordPressInstall::IN_PROGRESS);

        $this->deploy($user, $application)
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:516 (the field's message)
            ->assertJsonPath('errors.domain_id.0', OnboardingDeployService::WORDPRESS_PROJECT);

        $this->assertUntouched($application);
    }

    public function test_a_project_whose_wordpress_install_failed_still_takes_the_repository(): void
    {
        $user = User::factory()->create();
        $application = $this->wordPressSite($user, WordPressInstall::FAILED);

        $this->deploy($user, $application)->assertOk();

        Queue::assertPushed(ReplaceClassicOnboardingProjectJob::class, 1);
    }

    public function test_a_git_deploy_into_a_project_with_the_clients_own_files_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->domainStepProject($user, 'site1', ['status' => 'active', 'details' => ['template' => '']]);
        $this->fakeEngineDeploys('site1');
        $this->fakeDocumentRoot(['index.php', 'about.php']);

        $this->deploy($user, $application->fresh())
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:516 (the field's message)
            ->assertJsonPath('errors.domain_id.0', OnboardingDeployService::PROJECT_WITH_SITE);

        $this->assertUntouched($application);
    }

    public function test_a_git_deploy_into_an_imported_site_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->domainStepProject($user, 'site1', ['status' => 'active', 'details' => ['template' => '']]);
        WordPressImport::query()->create(['application_id' => $application->id, 'method' => WordPressImport::METHOD_WP_ADMIN, 'source_url' => 'https://blog.example.com', 'status' => WordPressImport::COMPLETED]);
        $this->fakeEngineDeploys('site1');
        Http::fake();

        $this->deploy($user, $application->fresh())
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:516 (the field's message)
            ->assertJsonPath('errors.domain_id.0', OnboardingDeployService::PROJECT_WITH_SITE);

        $this->assertUntouched($application);
    }

    public function test_the_untouched_domain_step_project_still_takes_the_repository(): void
    {
        $user = User::factory()->create();
        $application = $this->domainStepProject($user, 'site1', ['status' => 'active', 'details' => ['template' => '']]);
        $this->fakeEngineDeploys('site1');
        $this->fakeDocumentRoot(['index.html']);
        Http::fake();

        $this->deploy($user, $application->fresh())->assertOk();

        Queue::assertPushed(ReplaceClassicOnboardingProjectJob::class, 1);
    }

    /**
     * The classic project the plain domain step created, with a WordPress
     * install row of the given status.
     */
    private function wordPressSite(User $user, string $installStatus): Application
    {
        $application = $this->domainStepProject($user, 'site1', ['status' => 'active', 'details' => ['template' => '']]);
        WordPressInstall::query()->create(['application_id' => $application->id, 'status' => $installStatus, 'params' => []]);
        // No git install is listed and every other Engine call answers empty.
        $this->fakeEngineDeploys('site1');
        Http::fake();

        return $application->fresh();
    }

    private function deploy(User $user, Application $application): TestResponse
    {
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:500
        return $this->actingAs($user)->postJson('/api/projects/deploy', [
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'shared_access' => [],
            'source_type' => 'git',
            'repo_url' => self::REPO,
            'token' => null,
            'branch' => 'master',
            'env_vars' => [],
        ]);
    }

    private function assertUntouched(Application $application): void
    {
        $fresh = $application->fresh();
        $this->assertNull($fresh->replacing_at);
        $this->assertSame($application->status, $fresh->status);
        $this->assertNull($fresh->gitRepositoryUrl());
        Queue::assertNothingPushed();
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() !== 'GET'
            || str_contains($request->url(), '/source'));
    }
}
