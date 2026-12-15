<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\SimpleServiceOnboarding;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The plan's domain blacklist (the paid edition's `ServiceOnboarding`) on
 * every way a name gets onto a project, not only a new project's domain
 * step: an addon domain and its aliases, new aliases of a domain, and a
 * change of the main domain. A refused name never reaches the Engine.
 */
final class PlanDomainBlacklistTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeHostResolver();
        $this->fakePinnedProbe();
        $this->bindBlacklist(['blocked*.example.com']);
    }

    /**
     * A plan that blacklists the patterns (`Str::is`, as the paid plan
     * matches them) and is Community's in everything else.
     *
     * @param  list<string>  $patterns
     */
    private function bindBlacklist(array $patterns): void
    {
        $this->app->instance(ServiceOnboarding::class, new class($patterns) implements ServiceOnboarding
        {
            private SimpleServiceOnboarding $free;

            /**
             * @param  list<string>  $patterns
             */
            public function __construct(private array $patterns)
            {
                $this->free = new SimpleServiceOnboarding;
            }

            public function mode(HostingService $service): string
            {
                return $this->free->mode($service);
            }

            public function homeFields(HostingService $service): array
            {
                return $this->free->homeFields($service);
            }

            public function blockedThemes(HostingService $service): array
            {
                return [];
            }

            public function generatedDomain(HostingService $service, ?string $siteName): ?string
            {
                return null;
            }

            public function allowsDomain(HostingService $service, string $domain): bool
            {
                return ! Str::is($this->patterns, $domain);
            }

            public function siteName(HostingService $service, ?string $name, array $taken): ?string
            {
                return $name;
            }

            public function allowsProjectType(HostingService $service, string $type): bool
            {
                return true;
            }

            public function hasExternalWordPressBuilder(HostingService $service): bool
            {
                return false;
            }
        });
    }

    private function project(User $user): Application
    {
        return $this->syncedApplication($user);
    }

    public function test_an_addon_domain_on_the_blacklist_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        foreach (['blocked.example.com', 'WWW.Blocked2.example.com'] as $domain) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
                ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => $domain, 'type' => 'addon'])
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388
                ->assertJsonPath('errors.domain.0', 'The domain name is not available');
        }

        // An alias on the blacklist is refused too.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'shop.example.com', 'type' => 'addon', 'aliases' => ['blocked3.example.com']])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388
            ->assertJsonValidationErrors('domain');
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/domains'));

        // Another name is added as before.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'shop.example.com', 'type' => 'addon'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->assertJson(['success' => true]);
    }

    public function test_a_new_alias_on_the_blacklist_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:319 -> domains update
        Http::fake(['engine.example.com/*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", ['aliases' => ['www.shop.example.com', 'blocked.example.com']])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonValidationErrors('aliases');
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'PUT');
    }

    public function test_a_main_domain_change_to_a_name_on_the_blacklist_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->project($user);
        $before = $application->domain;
        // Engine: core/app/Http/Controllers/UserController.php:1352 -> UserController::update
        Http::fake([
            'engine.example.com/api/projects/site1/domains/*/tunnels' => Http::response(['data' => []]),
            'engine.example.com/api/projects/site1' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
            ->putJson("/api/projects/{$application->id}/change-domain/domain", ['domain' => 'blocked3.example.com'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/DetailsView.vue:283
            ->assertJsonPath('errors.domain.0', 'The domain name is not available');

        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/projects/site1'));
        $this->assertSame($before, $application->fresh()?->domain);
    }
}
