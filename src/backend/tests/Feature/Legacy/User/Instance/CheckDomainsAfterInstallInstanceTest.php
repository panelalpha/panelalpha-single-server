<?php

namespace Tests\Feature\Legacy\User\Instance;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's install-domain tests: the install answers 201 and queues the
 * install job on the classic project the domain step created; the domain is
 * presented without `www.`.
 */
class CheckDomainsAfterInstallInstanceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function assertInstalled(User $user, string $domain): void
    {
        Queue::fake();
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll; :300 -> projects storeAsync
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'site55', 'details' => ['username' => 'site55', 'domain' => $domain]]], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        $domainId = $this->actingAs($user)->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => $domain])->json('data.id');

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install, …)
        $response = $this->actingAs($user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $domainId,
            'install_method' => 'standard',
            'install_type' => 'clean',
            'name' => "custom {$domain}",
            'protocol' => 'https://',
            'domain' => $domain,
        ]);

        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
        $response->assertStatus(201)
            ->assertJsonPath('data.id', $domainId)
            ->assertJsonPath('data.domain', preg_replace('/^www\./', '', $domain))
            ->assertJsonPath('data.async_status.installation', 'in_progress');
        Queue::assertPushed(InstallWordPressJob::class, fn (InstallWordPressJob $job): bool => $job->applicationId === $domainId);
        $this->assertSame("https://{$domain}", Application::query()->findOrFail($domainId)->wordpressInstall?->params['url']);
    }

    public function test_can_install_instance_in_main_domain_without_www_prefix(): void
    {
        $user = User::factory()->create();

        $this->assertInstalled($user, 'main.without-www.dev');
    }

    public function test_can_install_instance_in_addon_domain_without_www_prefix(): void
    {
        $user = User::factory()->create();

        $this->assertInstalled($user, 'addon.without-www.dev');
    }

    public function test_can_install_instance_in_subdomain_without_www_prefix(): void
    {
        $user = User::factory()->create();

        $this->assertInstalled($user, 'sub.main.without-www.dev');
    }

    public function test_can_install_instance_in_main_domain_with_www_prefix(): void
    {
        $user = User::factory()->create();

        $this->assertInstalled($user, 'www.main.with-www.dev');
    }

    public function test_can_install_instance_in_addon_domain_with_www_prefix(): void
    {
        $user = User::factory()->create();

        $this->assertInstalled($user, 'www.addon.with-www.dev');
    }

    public function test_can_install_instance_in_subdomain_with_www_prefix(): void
    {
        $user = User::factory()->create();

        $this->assertInstalled($user, 'www.sub.main.with-www.dev');
    }
}
