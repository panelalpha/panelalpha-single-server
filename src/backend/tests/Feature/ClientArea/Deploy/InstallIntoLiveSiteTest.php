<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\WordPressInstallService;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The domain step's marker stays on a classic project until a git deploy
 * replaces it, so files put in through the File Manager, FTP or SSH do not
 * clear it. The install reads the document root and installs only into one
 * that holds nothing but what the server put there itself: on an Engine, its
 * placeholder page.
 */
final class InstallIntoLiveSiteTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_domain_step_project_with_the_clients_own_files_is_refused_and_loses_the_marker(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        $this->fakeDocumentRoot(['index.php', 'index.html', 'about.php']);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $application->id])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (key 0 shows the message alone)
            ->assertJsonPath('errors.0.0', WordPressInstallService::NOT_NEW_SITE);

        Queue::assertNotPushed(InstallWordPressJob::class);
        $this->assertSame(0, WordPressInstall::query()->count());
        $this->assertNull($application->fresh()?->onboarding_at);
    }

    public function test_the_domain_step_project_with_only_the_placeholder_page_installs(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        $this->fakeDocumentRoot(['index.html']);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $application->id])
            // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
            ->assertCreated()->assertJsonPath('data.id', $application->id);

        Queue::assertPushed(InstallWordPressJob::class);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/files/list')
            && str_contains(urldecode($request->url()), 'path=/site1.example.com/public_html'));
    }

    public function test_what_the_server_puts_there_itself_is_no_site_of_the_clients(): void
    {
        Queue::fake();
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $application = $this->domainStepProject($user);
        $serverTypes = Mockery::mock(ServerTypes::class)->shouldIgnoreMissing();
        $serverTypes->shouldReceive('ofServer')->andReturn(ServerTypes::ENGINE);
        $serverTypes->shouldReceive('newProjectEntries')->with($application->engine_id)->andReturn(['index.html', '.htaccess', '.well-known']);
        $this->app->instance(ServerTypes::class, $serverTypes);
        $this->fakeDocumentRoot(['.htaccess', '.well-known']);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171
        $this->actingAs($user)->postJson('/api/projects/install', ['service_id' => VirtualService::ID, 'domain_id' => $application->id])
            // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
            ->assertCreated()->assertJsonPath('data.id', $application->id);

        Queue::assertPushed(InstallWordPressJob::class);
    }
}
