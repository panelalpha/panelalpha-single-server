<?php

namespace Tests\Feature\ClientArea\DomainChange;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\ClientArea\Hosting\PinnedProbe;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A project whose Engine domain starts with `www.` is shown without the prefix, as the old panel
 * stored it (`Helper::removeWwwPrefix`), with `url` on the host the Engine serves. The mirror and every
 * Engine call keep the Engine's name; a domain the CA sends back as shown is mapped to it first.
 */
class PresentedDomainTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const ENGINE_DOMAIN = 'www.site1.example.com';

    private const PRESENTED = 'site1.example.com';

    private function application(User $user): Application
    {
        return $this->syncedApplication($user, 'site1', [
            'domain' => self::ENGINE_DOMAIN,
            'domain_names' => [self::ENGINE_DOMAIN],
            'config' => ['ip_addresses' => ['ipv4' => [TestNetwork::public(10)]]],
        ]);
    }

    /**
     * The project's Engine domain list.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private function domainList(array $names): array
    {
        $rows = [];
        foreach ($names as $i => $name) {
            $rows[] = ['id' => $i + 1, 'domain' => $name, 'type' => $i === 0 ? 'main' : 'addon', 'details' => ['force_https_redirect' => false]];
        }

        return ['data' => $rows];
    }

    public function test_the_project_list_and_detail_show_the_domain_without_www(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The mirror keeps the Engine's name.
        $this->assertSame(self::ENGINE_DOMAIN, $application->domain);

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:492
            ->assertJsonPath('data.0.domain', self::PRESENTED)
            ->assertJsonPath('data.0.url', 'https://'.self::ENGINE_DOMAIN);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs($user)->getJson("/api/projects/{$application->id}")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/services/ServiceLimitsButton.vue:56
            ->assertJsonPath('data.domain', self::PRESENTED)
            ->assertJsonPath('data.url', 'https://'.self::ENGINE_DOMAIN);

        $this->assertSame(self::ENGINE_DOMAIN, $application->fresh()?->domain);
    }

    public function test_a_notification_carries_the_domain_without_www(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The socket payload (presentSlim) and the stored copy (present) feed
        // the CA's `instanceResource` (Instances.js:112-113).
        $presenter = app(ProjectPresenter::class);
        $slim = $presenter->presentSlim($application, $user);
        $full = $presenter->present($application, $user);

        $this->assertSame(self::PRESENTED, $slim['domain']);
        $this->assertSame('https://'.self::ENGINE_DOMAIN, $slim['url']);
        $this->assertSame(self::PRESENTED, $full['domain']);
        $this->assertSame('https://'.self::ENGINE_DOMAIN, $full['url']);
    }

    public function test_home_and_services_show_the_domain_without_www(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding-service.ts:28
            ->assertJsonPath('user.services.0.hosting_accounts.0.domain', self::PRESENTED);

        // CA: src/frontend/client-area/src/views/account/services/services.api.ts:8 (Api.get("/services"))
        $this->actingAs($user)->getJson('/api/services')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/services/ServicesView.vue:39
            ->assertJsonPath('data.0.domain', self::PRESENTED)
            // CA reads: src/frontend/client-area/src/views/account/services/services.types.ts:19
            ->assertJsonPath('data.0.instances.0.domain', self::PRESENTED)
            // CA reads: src/frontend/client-area/src/views/account/services/services.types.ts:21
            ->assertJsonPath('data.0.server_accounts.0.domain', self::PRESENTED);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:124
        $this->actingAs($user)->getJson('/api/services/'.VirtualService::ID.'/domains?search_term=site1')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:163
            ->assertExactJson(['data' => [['id' => $application->id, 'domain' => self::PRESENTED]]]);
    }

    public function test_the_onboarding_domain_step_answers_the_domain_without_www(): void
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll; :300 -> projects storeAsync
        Http::fake([
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'shop']], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        $response = $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => 'www.shop.example.com'])
            ->assertStatus(202);
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:163
        $response->assertJsonPath('data.domain', 'shop.example.com');

        // The Engine creates the project with the requested name; the mirror keeps it.
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/projects')
            && $request['domain'] === 'www.shop.example.com');
        $this->assertSame('www.shop.example.com', Application::query()->where('engine_username', 'shop')->value('domain'));
    }

    /**
     * An activity payload carries the presented (prefix-free) domain of the
     * project it names. Change Domain refuses a `www.` name, so the value that differs from the Engine's is covered on the
     * delete action of a project the Engine holds with `www.`.
     */
    public function test_the_activity_payloads_carry_the_domain_without_www(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $id = $application->id;
        $this->fakeHostResolver();
        $this->fakePinnedProbe();

        // Engine: core/app/Http/Controllers/UserController.php:1389 -> UserController::destroy
        Http::fake([
            'engine.example.com/api/projects/site1' => Http::response(null, 204),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
        $this->actingAs($user)->deleteJson("/api/projects/{$id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])->assertOk();

        $log = ActivityLog::query()->latest('id')->firstOrFail();
        $this->assertSame('user.instance.delete', $log->action);
        $this->assertSame(self::PRESENTED, $log->payload['App\\Models\\Application:'.$id]['domain'] ?? null);
    }

    public function test_php_settings_sent_with_the_presented_domain_reach_the_engine_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response($this->domainList([self::ENGINE_DOMAIN])),
            // Engine: core/app/Http/Controllers/DomainController.php:98 -> php-directives
            'engine.example.com/api/domains/'.self::ENGINE_DOMAIN.'/php-directives' => Http::response(['data' => ['memory_limit' => '256M']]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:85
            ->getJson("/api/server-accounts/{$application->id}/domains/".self::PRESENTED.'/php-settings')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:89
            ->assertJsonPath('directives.0', ['directive' => 'memory_limit', 'value' => '256M']);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->putJson("/api/server-accounts/{$application->id}/domains/".self::PRESENTED.'/php-settings', [
                ['directive' => 'memory_limit', 'value' => '512M', 'type' => 'text', 'options' => [], 'editing' => false],
            ])
            ->assertOk();

        // Engine: core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/'.self::ENGINE_DOMAIN.'/php-directives')
            && $request['settings'] === ['memory_limit' => '512M']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/domains/'.self::PRESENTED));
    }

    public function test_ssl_routes_sent_with_the_presented_domain_reach_the_engine_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $certificate = [
            'certificate' => 'CERT-TEXT',
            'common_name' => self::ENGINE_DOMAIN,
            'issuer_name' => 'R11',
            'not_before' => 1,
            'not_after' => 2,
            'domains' => [self::ENGINE_DOMAIN],
            'self_signed' => false,
            'covers_domain' => true,
        ];

        Http::fake([
            // Defensive (not an Engine shape): an Engine before 2.2.0 has no ssl-check route, the framework answers 404
            'engine.example.com/api/projects/*/domains/*/ssl-check' => Http::response(['message' => 'Not Found'], 404),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response($this->domainList([self::ENGINE_DOMAIN])),
            // Engine: core/app/Http/Controllers/User/DomainController.php:107 -> installed-ssl-cert
            'engine.example.com/api/projects/site1/domains/'.self::ENGINE_DOMAIN.'/installed-ssl-cert' => Http::response(['data' => $certificate]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:515 -> install-ssl-cert
            'engine.example.com/api/projects/site1/domains/'.self::ENGINE_DOMAIN.'/install-ssl-cert' => Http::response(['data' => ['domain' => self::ENGINE_DOMAIN]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:524 -> request-ssl-cert
            'engine.example.com/api/projects/site1/domains/'.self::ENGINE_DOMAIN.'/request-ssl-cert' => Http::response(['data' => ['status' => 'requested']]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains update
            'engine.example.com/api/projects/site1/domains/'.self::ENGINE_DOMAIN => Http::response(['data' => ['domain' => self::ENGINE_DOMAIN]]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=".self::PRESENTED)
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/ssl/security-ssl.ts:17
            ->assertJsonPath('data.issuer_name', 'R11');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:25
            ->putJson("/api/server-accounts/{$application->id}/ssl/settings/".self::PRESENTED, ['force_https_redirect' => true])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:14
            ->assertJsonPath('data.certificate_installed', true);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/order", ['domain' => self::PRESENTED, 'provider_id' => 1])
            ->assertOk();

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => self::PRESENTED,
                'certificate_id' => null,
                'certificate' => 'CERT',
                'key' => 'KEY',
                'cabundle' => 'CA',
            ])
            ->assertOk();

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/'.self::ENGINE_DOMAIN)
            && $request['force_https_redirect'] === true);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/domains/'.self::ENGINE_DOMAIN.'/request-ssl-cert'));
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/'.self::ENGINE_DOMAIN.'/install-ssl-cert'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/domains/'.self::PRESENTED));
    }

    public function test_an_engine_domain_of_exactly_the_sent_name_wins(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The project also has an addon of exactly the presented name, so the
        // CA's domain list row for that addon keeps its own name.
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response($this->domainList([self::ENGINE_DOMAIN, self::PRESENTED])),
            // Engine: core/app/Http/Controllers/User/DomainController.php:524 -> request-ssl-cert
            'engine.example.com/api/projects/site1/domains/'.self::PRESENTED.'/request-ssl-cert' => Http::response(['data' => ['status' => 'requested']]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/order", ['domain' => self::PRESENTED, 'provider_id' => 1])
            ->assertOk();

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/domains/'.self::PRESENTED.'/request-ssl-cert'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/domains/'.self::ENGINE_DOMAIN.'/'));
    }

    public function test_a_domain_without_www_keeps_its_name_and_costs_no_domain_read(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:524 -> request-ssl-cert
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response(['data' => ['status' => 'requested']]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/order", ['domain' => 'site1.example.com', 'provider_id' => 1])
            ->assertOk();

        // No extra `GET domains` for a project whose domain has no `www.`.
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/projects/site1/domains'));
    }

    public function test_the_detected_certificate_reads_the_engine_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            'engine.example.com/api/projects/site1/domains/'.self::ENGINE_DOMAIN.'/ssl-check' => Http::response(['data' => $this->engineSslCheck(self::ENGINE_DOMAIN)]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response($this->domainList([self::ENGINE_DOMAIN])),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=".self::PRESENTED)
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:116
            ->assertJsonPath('data.issuer_name', "Let's Encrypt")
            ->assertJsonPath('data.status', 'trusted');
    }
}
