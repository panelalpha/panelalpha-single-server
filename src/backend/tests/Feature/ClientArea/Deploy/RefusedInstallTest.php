<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Http\Requests\Project\InstallWordPressRequest;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\ClassicOnboardingGitAttacher;
use PanelAlpha\ClientArea\Projects\RunState;
use PanelAlpha\ClientArea\Projects\WordPressImportService;
use PanelAlpha\ClientArea\Projects\WordPressInstallService;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The domain step creates the project before `POST /projects/install` checks
 * the form. A refused install left that project reading as still being created,
 * and later as an active site with nothing on it; it reads as a failed install
 * with the reason.
 */
final class RefusedInstallTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string NO_TEMPLATE = 'Installing a site from a template is not available.';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->user = User::factory()->create(['email' => 'owner@example.com']);
    }

    /**
     * @param  array<string, mixed>  $form
     */
    #[DataProvider('refusedForms')]
    public function test_a_refused_install_leaves_a_failed_project_with_the_reason(array $form, string $reason): void
    {
        $application = $this->domainStepProject($this->user);

        $this->install($application, $form)->assertStatus(422);

        Queue::assertNotPushed(InstallWordPressJob::class);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($this->user)->getJson('/api/projects')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the list item; `status_warnings` at :19)
            ->assertJsonPath('data.0.async_status.installation', 'failed')
            ->assertJsonPath('data.0.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.0.status_warnings', ['The installation failed: '.$reason]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedForms(): array
    {
        return [
            'a template that is not offered' => [['install_type' => 'template', 'instance_template_id' => 999], self::NO_TEMPLATE],
            'a form the request refuses' => [['type' => 'custom'], InstallWordPressRequest::TYPE_NOT_WORDPRESS],
        ];
    }

    public function test_a_corrected_form_installs_into_the_same_project(): void
    {
        $application = $this->domainStepProject($this->user);
        $this->install($application, ['install_type' => 'template', 'instance_template_id' => 999])->assertStatus(422);

        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
        $this->install($application)->assertCreated()->assertJsonPath('data.async_status.installation', 'in_progress');

        Queue::assertPushed(InstallWordPressJob::class, 1);
        $this->assertArrayNotHasKey('refused', $application->fresh()->wordpressInstall->params ?? []);
    }

    public function test_try_again_after_a_refusal_says_why_and_what_to_do(): void
    {
        $application = $this->domainStepProject($this->user);
        $this->install($application, ['install_type' => 'template', 'instance_template_id' => 999])->assertStatus(422);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($this->user)->putJson("/api/projects/{$application->id}/retry-install")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43 (key 0 shows the message alone)
            ->assertJsonPath('errors.0.0', 'WordPress was not installed: '.self::NO_TEMPLATE.' Delete this project and create the site again.');

        Queue::assertNotPushed(InstallWordPressJob::class);
    }

    public function test_a_refused_form_for_a_live_project_changes_nothing_there(): void
    {
        $live = $this->syncedApplication($this->user);

        $this->install($live, ['type' => 'custom'])->assertStatus(422);
        $this->install($live, ['install_type' => 'template', 'instance_template_id' => 999])->assertStatus(422);

        $this->assertSame(0, WordPressInstall::query()->count());
    }

    public function test_a_refused_form_keeps_an_install_that_runs_or_can_be_retried(): void
    {
        $application = $this->domainStepProject($this->user);
        $this->install($application)->assertCreated();

        foreach ([WordPressInstall::IN_PROGRESS, WordPressInstall::FAILED] as $status) {
            $application->wordpressInstall()->update(['status' => $status]);
            $this->install($application, ['type' => 'custom'])->assertStatus(422);

            $install = $application->wordpressInstall()->firstOrFail();
            $this->assertSame($status, $install->status);
            $this->assertArrayHasKey('admin_user', $install->params);
        }
    }

    public function test_files_put_in_after_a_refusal_are_not_installed_over(): void
    {
        $application = $this->domainStepProject($this->user);
        $this->install($application, ['install_type' => 'template', 'instance_template_id' => 999])->assertStatus(422);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> DomainCollection (the main domain's document root)
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['document_root' => '/site1.example.com/public_html']],
            ]]),
            // Engine: core/app/Http/Controllers/User/FileController.php:599 -> files/list, {data:[FileEntry], meta:{path,truncated,total}}
            'engine.example.com/api/projects/site1/files/list*' => Http::response(['data' => [
                ['name' => 'index.php', 'path' => '/site1.example.com/public_html/index.php', 'type' => 'file', 'size' => 10],
            ], 'meta' => ['path' => '/site1.example.com/public_html', 'truncated' => false, 'total' => 1]]),
        ]);

        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (key 0 shows the message alone)
        $this->install($application)->assertStatus(422)->assertJsonPath('errors.0.0', WordPressInstallService::NOT_NEW_SITE);

        Queue::assertNotPushed(InstallWordPressJob::class);
    }

    public function test_an_import_takes_the_project_over(): void
    {
        $imported = $this->domainStepProject($this->user);
        $this->install($imported, ['install_type' => 'template', 'instance_template_id' => 999])->assertStatus(422);
        app(WordPressImportService::class)->record($imported->refresh(), 'https://old.example.com', []);
        $this->assertSame(1, WordPressImport::query()->count());
        $this->assertSame(0, WordPressInstall::query()->count());
    }

    public function test_a_git_deploy_takes_the_project_over(): void
    {
        $deployed = $this->domainStepProject($this->user);
        $this->install($deployed, ['install_type' => 'template', 'instance_template_id' => 999])->assertStatus(422);
        // Engine: core/app/Http/Controllers/SourceRefsController.php:80 -> SourceRefsController::refs
        Http::fake(['engine.example.com/api/source/refs' => Http::response(['data' => ['branches' => ['main']]])]);
        app(ClassicOnboardingGitAttacher::class)->attach($deployed->refresh(), ['git_repo' => 'https://github.com/acme/shop', 'git_branch' => null, 'git_token' => null, 'env_vars' => []], 'done', 'failed');
        $this->assertNotNull($deployed->refresh()->replacing_at);
        $this->assertSame(0, WordPressInstall::query()->count());
    }

    /**
     * @param  array<string, mixed>  $form
     */
    private function install(Application $application, array $form = []): TestResponse
    {
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        return $this->actingAs($this->user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $application->id] + $form);
    }
}
