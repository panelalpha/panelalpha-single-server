<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Projects\OnboardingDomainStep;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The names a project answers for and the checks of a new project's domain:
 *
 * - a create on a domain waits for another create on the same domain (each
 *   Engine refuses a parallel create only of its own projects);
 * - the shared base domain is refused before the Engine is asked;
 * - the old main domain is free as soon as Change Domain succeeds;
 * - a domain update with the same alias twice is refused.
 */
final class NewProjectDomainChecksTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_a_create_on_a_domain_another_create_holds_is_refused_without_an_engine_create(): void
    {
        $user = User::factory()->create();
        $this->syncedApplication($user);
        config(['client-area.domain_claim_wait' => 0]);
        $running = OnboardingDomainStep::domainClaimLock('race.example.org');
        $this->assertTrue($running->get());

        try {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:124 (the domain step's create)
            $response = $this->actingAs($user)->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => 'WWW.Race.example.org']);
        } finally {
            $running->release();
        }

        $response->assertStatus(409);
        $this->assertSame([OnboardingDomainStep::DOMAIN_BEING_CLAIMED], $response->json('errors.domain'));
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects'));
    }

    public function test_the_shared_base_domain_is_refused_before_the_engine_is_asked(): void
    {
        $user = User::factory()->create();
        $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/SystemController.php:71 -> SystemController::info (`sites_base_domain`)
        Http::fake(['engine.example.com/api/system/info' => Http::response(['data' => ['sites_base_domain' => 'sites.example.net']])]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:124 (the domain step's create)
        $response = $this->actingAs($user)->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => 'sites.example.net']);

        $response->assertStatus(422);
        $this->assertSame([sprintf(DomainValidation::PLATFORM_BASE, 'sites.example.net')], $response->json('errors.domain'));
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects'));
    }

    public function test_the_old_main_domain_is_free_as_soon_as_change_domain_succeeds(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/UserController.php:1352 -> UserController::update
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => ['id' => 10, 'username' => 'site1', 'domain' => 'shop.example.com']])]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/change-domain/domain", ['domain' => 'shop.example.com'])->assertOk();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:130
        $this->actingAs($user)->getJson('/api/services/'.VirtualService::ID.'/domains/validate?domain=site1.example.com')->assertOk();
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:130 (the new name is in use at once)
        $this->actingAs($user)->getJson('/api/services/'.VirtualService::ID.'/domains/validate?domain=shop.example.com')->assertStatus(422);
    }

    public function test_a_domain_update_with_the_same_alias_twice_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
        $response = $this->actingAs($user)->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", [
            'aliases' => ['www.site1.example.com', 'x.example.test', 'X.example.test'],
        ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('aliases.2', (array) $response->json('errors'));
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PUT');
    }
}
