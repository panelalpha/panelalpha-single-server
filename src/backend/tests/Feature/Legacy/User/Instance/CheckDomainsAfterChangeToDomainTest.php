<?php

namespace Tests\Feature\Legacy\User\Instance;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's server-account domain and change-domain/domain tests, with
 * no network (`fakePinnedProbe()`).
 *
 * The Engine's rename answer is stored verbatim in `applications.domain`; as in
 * 1.x, `data.domain` drops a `www.` prefix (`Application::presentedDomain()`)
 * while `data.url` keeps the host the Engine serves.
 */
class CheckDomainsAfterChangeToDomainTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeHostResolver();
        $this->fakePinnedProbe();
    }

    private function application(User $user): Application
    {
        return $this->syncedApplication($user);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createDomain(User $user, Application $application, array $payload): void
    {
        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
        Http::fake([
            'engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", $payload)
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/projects/site1/domains')
            && ($request['domain'] ?? null) === $payload['domain']
            && ($request['type'] ?? null) === $payload['type']);
    }

    private function changeToDomain(User $user, Application $application, string $engineDomain): TestResponse
    {
        Http::fake([
            // The panel releases its preview tunnels before the rename (none here).
            // Engine: core/app/Http/Controllers/User/TunnelController.php:64 -> TunnelController::index
            'engine.example.com/api/projects/site1/domains/*/tunnels' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/UserController.php:1352 -> UserController::update
            'engine.example.com/api/projects/site1' => Http::response(['data' => [
                'id' => 10, 'username' => 'site1', 'domain' => $engineDomain,
            ]]),
        ]);

        $response = $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
            ->putJson("/api/projects/{$application->id}/change-domain/domain", ['domain' => $engineDomain]);

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/projects/site1')
            && ($request['domain'] ?? null) === $engineDomain);

        return $response;
    }

    /**
     * The Engine prefixes its own `www` alias to the name it is given
     * (`www.www.example.com`), so a `www.` name is refused before the Engine
     * call, as the Add Domain form refuses it.
     */
    public function test_change_to_a_domain_with_a_www_prefix_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $before = $application->fresh()?->domain;

        // Engine: core/app/Http/Controllers/UserController.php:1352 -> UserController::update
        Http::fake([
            'engine.example.com/api/projects/site1/domains/*/tunnels' => Http::response(['data' => []]),
            'engine.example.com/api/projects/site1' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
            ->putJson("/api/projects/{$application->id}/change-domain/domain", ['domain' => 'www.shop.example.com'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/DetailsView.vue:283
            ->assertJsonPath('errors.domain.0', "Domain cannot start with 'www.'");

        Http::assertNotSent(fn ($request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/projects/site1'));
        $this->assertSame($before, $application->fresh()?->domain);
    }

    public function test_can_change_to_domain_to_existing_domain_without_www_prefix(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $domain = fake()->domainName;

        $this->createDomain($user, $application, ['domain' => $domain, 'type' => 'addon']);

        $response = $this->changeToDomain($user, $application, $domain);

        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
        $response->assertOk()
            ->assertJsonPath('data.domain', $domain)
            ->assertJsonPath('data.url', "https://{$domain}")
            ->assertJsonPath('data.status', 'active');

        $this->assertSame($domain, $application->fresh()->domain);
    }

    public function test_can_change_to_domain_to_existing_subdomain_without_www_prefix(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $subdomain = fake()->word().'.'.$application->domain;

        $this->createDomain($user, $application, [
            'domain' => $subdomain,
            'type' => 'sub',
            'parent_domain' => $application->domain,
        ]);

        $response = $this->changeToDomain($user, $application, $subdomain);

        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
        $response->assertOk()
            ->assertJsonPath('data.domain', $subdomain)
            ->assertJsonPath('data.url', "https://{$subdomain}")
            ->assertJsonPath('data.status', 'active');

        $this->assertSame($subdomain, $application->fresh()->domain);
    }

    /** The answer is the one of a change, without a rename to the name the project has. */
    public function test_can_change_to_domain_to_own_domain_without_www_prefix(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $domain = $application->domain;

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/change-domain/domain", ['domain' => $domain])
            ->assertOk()
            ->assertJsonPath('data.domain', $domain)
            ->assertJsonPath('data.url', "https://{$domain}")
            ->assertJsonPath('data.status', 'active');

        $this->assertSame($domain, $application->fresh()->domain);
        Http::assertNotSent(static fn ($request): bool => $request->method() === 'PUT');
    }

    public function test_can_change_to_domain_to_not_existing_addon_domain_without_www_prefix(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $domain = fake()->domainName;

        $response = $this->changeToDomain($user, $application, $domain);

        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
        $response->assertOk()
            ->assertJsonPath('data.domain', $domain)
            ->assertJsonPath('data.url', "https://{$domain}")
            ->assertJsonPath('data.status', 'active');

        $this->assertSame($domain, $application->fresh()->domain);
    }

    public function test_can_change_to_domain_to_not_existing_subdomain_without_www_prefix(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $subdomain = fake()->word().'.'.$application->domain;

        $response = $this->changeToDomain($user, $application, $subdomain);

        // CA reads: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
        $response->assertOk()
            ->assertJsonPath('data.domain', $subdomain)
            ->assertJsonPath('data.url', "https://{$subdomain}")
            ->assertJsonPath('data.status', 'active');

        $this->assertSame($subdomain, $application->fresh()->domain);
    }
}
