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
 * The 1.x panel's server-account domain and change-domain/subdomain tests,
 * with no network (`fakePinnedProbe()`). The subdomain base is the Engine's
 * `GET system/info` `sites_base_domain`.
 *
 * The Engine's rename answer is stored verbatim in `applications.domain`; as in
 * 1.x, `data.domain` drops a `www.` prefix (`Application::presentedDomain()`)
 * while `data.url` keeps the host the Engine serves.
 */
class CheckDomainsAfterChangeToSubdomainTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * The sites base domain. Not `panelalpha.online`: the Engine refuses to
     * rename a main domain into that zone (`MainDomainRename`, `domain_proxy_zone`).
     */
    private const BASE_DOMAIN = 'sites.example.net';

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

    private function changeToSubdomain(User $user, Application $application, string $subdomain): TestResponse
    {
        $full = "{$subdomain}.".self::BASE_DOMAIN;

        // Engine: core/app/Http/Controllers/SystemController.php:41 -> SystemController::info
        // Engine: core/app/Http/Controllers/UserController.php:1352 -> UserController::update
        Http::fake([
            'engine.example.com/api/system/info' => Http::response(['data' => [
                'sites_base_domain' => self::BASE_DOMAIN,
            ]]),
            // The panel releases its preview tunnels before the rename (none here).
            // Engine: core/app/Http/Controllers/User/TunnelController.php:64 -> TunnelController::index
            'engine.example.com/api/projects/site1/domains/*/tunnels' => Http::response(['data' => []]),
            'engine.example.com/api/projects/site1' => Http::response(['data' => [
                'id' => 10, 'username' => 'site1', 'domain' => $full,
            ]]),
        ]);

        $response = $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:140
            ->putJson("/api/projects/{$application->id}/change-domain/subdomain", [
                'subdomain' => $subdomain,
                'domain' => self::BASE_DOMAIN,
            ]);

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/projects/site1')
            && ($request['domain'] ?? null) === $full);

        return $response;
    }

    /**
     * A `www.` name would become the project's main domain and
     * the Engine prefixes its own `www` alias to it (`www.www.…`); the change
     * is refused before any Engine call, as the Add Domain form refuses it.
     */
    public function test_change_to_a_subdomain_with_a_www_prefix_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $before = $application->fresh()?->domain;

        // Engine: core/app/Http/Controllers/SystemController.php:41 -> SystemController::info
        Http::fake([
            'engine.example.com/api/system/info' => Http::response(['data' => [
                'sites_base_domain' => self::BASE_DOMAIN,
            ]]),
            'engine.example.com/api/projects/site1/domains/*/tunnels' => Http::response(['data' => []]),
            'engine.example.com/api/projects/site1' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:140
            ->putJson("/api/projects/{$application->id}/change-domain/subdomain", [
                'subdomain' => 'www.shop',
                'domain' => self::BASE_DOMAIN,
            ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/DetailsView.vue:283
            ->assertJsonPath('errors.domain.0', "Domain cannot start with 'www.'");

        Http::assertNotSent(fn ($request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/projects/site1'));
        $this->assertSame($before, $application->fresh()?->domain);
    }

    public function test_can_change_to_subdomain_to_existing_domain_without_www_prefix(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $sub = fake()->word();
        $subdomain = "{$sub}.".self::BASE_DOMAIN;

        $this->createDomain($user, $application, ['domain' => $subdomain, 'type' => 'addon']);

        $response = $this->changeToSubdomain($user, $application, $sub);

        // CA reads: src/frontend/client-area/src/views/projects/project/topbar/SetYourDomainModal.vue:70
        $response->assertOk()
            ->assertJsonPath('data.domain', $subdomain)
            ->assertJsonPath('data.url', "https://{$subdomain}")
            ->assertJsonPath('data.status', 'active');

        $this->assertSame($subdomain, $application->fresh()->domain);
    }

    public function test_can_change_to_subdomain_to_not_existing_addon_domain_without_www_prefix(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $sub = fake()->word();
        $subdomain = "{$sub}.".self::BASE_DOMAIN;

        $response = $this->changeToSubdomain($user, $application, $sub);

        // CA reads: src/frontend/client-area/src/views/projects/project/topbar/SetYourDomainModal.vue:70
        $response->assertOk()
            ->assertJsonPath('data.domain', $subdomain)
            ->assertJsonPath('data.url', "https://{$subdomain}")
            ->assertJsonPath('data.status', 'active');

        $this->assertSame($subdomain, $application->fresh()->domain);
    }
}
