<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Contracts\ServiceEmailUsage;
use PanelAlpha\ClientArea\Events\ProjectDomainChanged;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use PanelAlpha\ClientArea\Events\ProjectDomainDeleted;
use PanelAlpha\ClientArea\Events\SslCertificateInstalled;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Hosting\EnginePrimaryDomainSwitch;
use PanelAlpha\ClientArea\Hosting\ProxiedDomains;
use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Hosting\SslCertificateService;
use PanelAlpha\ClientArea\Jobs\Application\WatchDeployJob;
use PanelAlpha\ClientArea\Jobs\Application\WatchSslOrderJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\EngineSyncState;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\NoServiceEmailUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Domains, SSL, PHP version/settings and usage.
 * @see packages/client-area/src/mixins/DomainsActionsMixin.js:269, apis/Hosting.js:30 – the CA call sites
 * @see Engine core/routes/api.php:163-173 (domains, ssl certificates)
 */
class DomainsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        // The project's own public IP the pinned probes must use
        // (Engine UserResource `config.ip_addresses.ipv4`).
        return $this->syncedApplication($user, 'site1', [
            'config' => ['ip_addresses' => ['ipv4' => [TestNetwork::public(10)]]],
        ]);
    }

    public function test_domains_list_flattens_details_and_reports_meta(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => [
                'document_root' => '/site1.example.com/public_html',
                'redirect_enabled' => false,
                'redirect_url' => null,
                'force_https_redirect' => true,
                'aliases' => ['www.site1.example.com'],
            ], 'created_at' => null, 'updated_at' => null],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->getJson("/api/server-accounts/{$application->id}/domains")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:70
            ->assertJsonPath('data.0.domain', 'site1.example.com')
// CA reads: src/frontend/client-area/src/views/hosting/domains/HostingDomainsTable.vue:104
            ->assertJsonPath('data.0.document_root', '/site1.example.com/public_html')
// force_https_redirect: the committed Client Area does not read it from the domains list.
// CA reads: src/views/hosting/domains/HostingDomainsTable.vue:84 (the domain's aliases, read only)
            ->assertJsonPath('data.0.aliases', ['www.site1.example.com'])
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domains-list.ts:117
            ->assertJsonPath('meta.domain_types.0', 'addon');
    }

    public function test_domain_capabilities_follow_the_old_type_rules(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Old DomainResource::getCapabilities() over the Plesk driver
        // (packages/api/app/Http/Resources/User/ServerAccount/DomainResource.php:64-81,
        // AbstractDomains.php:102-132): primary only main/addon, SSL never alias,
        // docroot/redirect all four types – but no redirect for the main domain
        // (it would 301 the project's own URL). CA reads them at
        // components/dataIterator/tables/HostingDomainsTable.vue:160,187,212.
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => []],
            ['id' => 3, 'domain' => 'blog.site1.example.com', 'type' => 'sub', 'details' => []],
            ['id' => 4, 'domain' => 'alias.example.com', 'type' => 'alias', 'details' => []],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->getJson("/api/server-accounts/{$application->id}/domains")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.0.capabilities.can_set_as_primary', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.0.capabilities.can_manage_ssl', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.0.capabilities.can_update_document_root', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.0.capabilities.can_redirect', false)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.1.capabilities.can_redirect', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.1.capabilities.can_set_as_primary', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.1.capabilities.can_manage_ssl', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.2.capabilities.can_set_as_primary', false)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.2.capabilities.can_manage_ssl', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.2.capabilities.can_update_document_root', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.2.capabilities.can_redirect', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.3.capabilities.can_set_as_primary', false)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.3.capabilities.can_manage_ssl', false)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.3.capabilities.can_update_document_root', true)
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.3.capabilities.can_redirect', true);
    }

    public function test_create_update_delete_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store/update/destroy
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'shop.example.com', 'type' => 'addon'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->assertJson(['success' => true]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", ['document_root' => '/shop.example.com/public_html'])
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/shop.example.com")
            ->assertOk();
    }

    /**
     * The Engine refuses a change whose vhost nginx rejects with a 409 like a
     * busy project's; the client must tell a broken certificate from a wait.
     */
    public function test_a_vhost_the_web_server_refuses_reads_as_refused_not_busy(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $said = 'cannot load certificate "/opt/panelalpha/shared-hosting/webserver-config/nginx-proxy/ssl-certs/shop.example.com.pem": PEM_read_bio_X509_AUX() failed (SSL: error:0480006C:PEM routines::no start line)';

        // Engine: core/app/Exceptions/Handler.php:128 -> 409 webserver_config_rejected (Engine 2.5.0)
        Http::fake(['engine.example.com/api/projects/site1/domains/shop.example.com' => Http::response([
            'message' => 'The webserver refused the configuration this change renders (`nginx -t` failed), so it was not put in place: the sites keep the configuration they had, and this change is not served. nginx said: '.$said,
            'code' => 'webserver_config_rejected',
            'problems' => [['field' => 'domain', 'code' => 'webserver_config_rejected', 'message' => 'x']],
        ], 409)]);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", ['force_https_redirect' => true])
            ->assertStatus(409);

        $this->assertSame(
            EngineText::WEBSERVER_REJECTED.': cannot load certificate "[path]": PEM_read_bio_X509_AUX() failed (SSL: error:0480006C:PEM routines::no start line)',
            $response->json('message'),
        );
        $this->assertStringNotContainsString('/opt/', (string) $response->getContent());
        $this->assertStringNotContainsString(EngineText::SAFE_REFUSAL, (string) $response->getContent());
    }

    /**
     * The Engine reads its switches with `=== true`, so a `"1"` or `"0"` the
     * boolean rule takes is sent as the boolean it means.
     */
    public function test_domain_switches_are_sent_as_booleans(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:370 -> DomainController::update
            'engine.example.com/api/projects/site1/domains/shop.example.com' => Http::response(['data' => ['domain' => 'shop.example.com']]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:69 -> domains index (the names kept after the change)
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", ['force_https_redirect' => '1', 'redirect_enabled' => '0'])
            ->assertOk();

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
            && $request['force_https_redirect'] === true
            && $request['redirect_enabled'] === false);
    }

    public function test_an_enabled_redirect_needs_a_url_the_engine_would_refuse(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:319 -> Engine HTTP handler
        Http::fake(['engine.example.com/*' => Http::response(['data' => ['id' => 1]])]);

        foreach (['', null] as $url) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
                ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", [
                    'document_root' => '/shop.example.com/public_html',
                    'redirect_enabled' => true,
                    'redirect_url' => $url,
                ])
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
                ->assertJsonPath('errors.redirect_url.0', 'Enter the URL to redirect the domain to.');
        }

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/domains/shop.example.com'));

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", [
                'redirect_enabled' => false,
                'redirect_url' => '',
            ])
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", [
                'redirect_enabled' => true,
                'redirect_url' => 'https://go.example.com',
            ])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/domains/shop.example.com')
            && $request['redirect_url'] === 'https://go.example.com');
    }

    /**
     * The old edit form put `https://` before an address typed without a
     * scheme and sent its bare pre-filled `https://` as no address at all
     * (DomainsActionsMixin.js:374-383); the panel does the same for any caller.
     */
    public function test_a_redirect_url_without_a_scheme_gets_https(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:319 -> Engine HTTP handler
        Http::fake(['engine.example.com/*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", [
                'redirect_enabled' => true,
                'redirect_url' => ' go.example.com/landing ',
            ])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/domains/shop.example.com')
            && $request['redirect_url'] === 'https://go.example.com/landing');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", [
                'redirect_enabled' => true,
                'redirect_url' => 'https://',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.redirect_url.0', 'Enter the URL to redirect the domain to.');

        // A host with a port has no scheme of its own.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", [
                'redirect_enabled' => true,
                'redirect_url' => 'go.example.com:8080/landing',
            ])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request['redirect_url'] === 'https://go.example.com:8080/landing');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonWebRedirectUrls(): array
    {
        return [
            'mailto' => ['mailto:someone@example.com'],
            'ftp' => ['ftp://files.example.com'],
            'javascript' => ['javascript:alert(1)'],
        ];
    }

    /**
     * Only an http(s) target is one a visitor's browser follows; a scheme
     * without `//` (`mailto:`) is not a bare address to prefix with `https://`.
     */
    #[DataProvider('nonWebRedirectUrls')]
    public function test_a_redirect_url_with_another_scheme_is_refused(string $url): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:319 -> Engine HTTP handler
        Http::fake(['engine.example.com/*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", [
                'redirect_enabled' => true,
                'redirect_url' => $url,
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/row-actions.ts:103 (the refusal under the field)
            ->assertJsonPath('errors.redirect_url.0', 'The redirect url must be an http or https URL.');

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/domains/shop.example.com'));
    }

    /**
     * The Engine can hold a second `type: main` row the mirror does not name;
     * it is refused like the mirror's main, while an addon still redirects.
     */
    public function test_a_domain_the_engine_lists_as_main_cannot_be_redirected_either(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        // Engine: core/app/Http/Controllers/User/DomainController.php:319 -> Engine HTTP handler
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
                ['id' => 2, 'domain' => 'stale-main.example.com', 'type' => 'main', 'details' => []],
                ['id' => 3, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/*' => Http::response(['data' => ['id' => 1]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/stale-main.example.com", [
                'redirect_enabled' => true,
                'redirect_url' => 'https://example.com',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.redirect_enabled.0', ServerAccountService::MAIN_DOMAIN_REDIRECT);

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/domains/stale-main.example.com'));

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", [
                'redirect_enabled' => true,
                'redirect_url' => 'https://example.com',
            ])
            ->assertOk();
    }

    /**
     * The Engine resolves a name with a trailing dot to the same domain, so the
     * fully qualified spelling of a main domain is refused as the plain one is.
     *
     * @return array<string, array{string}>
     */
    public static function mainDomainsWithATrailingDot(): array
    {
        return [
            'the mirror\'s main domain' => ['site1.example.com.'],
            'the mirror\'s main domain in another case' => ['Site1.Example.com.'],
            'a domain the Engine lists as main' => ['stale-main.example.com.'],
        ];
    }

    #[DataProvider('mainDomainsWithATrailingDot')]
    public function test_a_main_domain_spelled_with_a_trailing_dot_cannot_be_redirected(string $domain): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
                ['id' => 2, 'domain' => 'stale-main.example.com', 'type' => 'main', 'details' => []],
            ]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:319 -> Engine HTTP handler
            'engine.example.com/*' => Http::response(['data' => ['id' => 1]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/{$domain}", [
                'redirect_enabled' => true,
                'redirect_url' => 'https://example.com/',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.redirect_enabled.0', ServerAccountService::MAIN_DOMAIN_REDIRECT);

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    public function test_the_main_domain_cannot_be_redirected_but_an_old_redirect_can_be_switched_off(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        // Engine: core/app/Http/Controllers/User/DomainController.php:319 -> Engine HTTP handler
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['redirect_enabled' => true, 'redirect_url' => 'https://elsewhere.example.com']],
            ]]),
            'engine.example.com/*' => Http::response(['data' => ['id' => 1]]),
        ]);

        // A main domain that still redirects offers the redirect, so it can be switched off.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->getJson("/api/server-accounts/{$application->id}/domains")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->assertJsonPath('data.0.capabilities.can_redirect', true);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", [
                'type' => 'main',
                'redirect_enabled' => true,
                'redirect_url' => 'https://go.example.com',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.redirect_enabled.0', ServerAccountService::MAIN_DOMAIN_REDIRECT);

        // The same name in another letter case is the same domain: the Engine finds it, so the guard must too.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/SITE1.Example.COM", [
                'redirect_enabled' => true,
                'redirect_url' => 'https://go.example.com',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.redirect_enabled.0', ServerAccountService::MAIN_DOMAIN_REDIRECT);
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/SITE1.Example.COM")
            ->assertStatus(422);

        Http::assertNotSent(fn ($request) => in_array($request->method(), ['PUT', 'DELETE'], true)
            && str_ends_with(strtolower((string) parse_url($request->url(), PHP_URL_PATH)), '/domains/site1.example.com'));

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", [
                'type' => 'main',
                'redirect_enabled' => false,
                'redirect_url' => '',
            ])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/domains/site1.example.com')
            && $request['redirect_enabled'] === false);
    }

    public function test_an_addon_domain_is_created_with_its_www_alias(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'shop.example.com', 'type' => 'addon'])
            ->assertOk();

        // The Engine adds a `www` alias to a main domain only, so the panel adds
        // this one itself (the Engine's `POST E:/domains` takes it, openapi-2.3.0).
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/projects/site1/domains')
            && $request['domain'] === 'shop.example.com'
            && $request['aliases'] === ['www.shop.example.com']);

        // A subdomain and a name the Engine itself normalizes get none.
        foreach ([['domain' => 'blog.site1.example.com', 'type' => 'sub'], ['domain' => 'www.pretty.example.com', 'type' => 'addon']] as $body) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
                ->postJson("/api/server-accounts/{$application->id}/domains", $body)
                ->assertOk();

            Http::assertSent(fn ($request): bool => $request->method() === 'POST'
                && str_ends_with($request->url(), '/projects/site1/domains')
                && $request['domain'] === $body['domain']
                && ! isset($request['aliases']));
        }
    }

    /**
     * A name below the project's own main or addon domain is sent as the closest
     * own domain's subdomain, so it does not count against the plan's addon domains.
     */
    public function test_an_addon_name_below_the_projects_own_domain_is_created_as_its_subdomain(): void
    {
        Event::fake([ProjectDomainCreated::class]);
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake(function (HttpRequest $request) {
            if ($request->method() === 'POST') {
                // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
                return Http::response(['data' => ['id' => 3]]);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            return Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
                ['id' => 2, 'domain' => 'shop.site1.example.com', 'type' => 'addon', 'details' => []],
            ]]);
        });

        $sent = [
            'news.site1.example.com' => ['type' => 'addon', 'parent' => 'site1.example.com'],
            'eu.shop.site1.example.com' => ['type' => 'addon', 'parent' => 'shop.site1.example.com'],
            'blog.site1.example.com' => ['type' => 'subdomain', 'parent_domain' => 'site1.example.com', 'parent' => 'site1.example.com'],
        ];
        foreach ($sent as $domain => $body) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71 (new: `type: subdomain`, the Engine's own name, as an API client sends it)
                ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => $domain, ...array_diff_key($body, ['parent' => true])])
                ->assertOk();

            Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
                && $request['domain'] === $domain
                && $request['type'] === 'sub'
                && $request['parent_domain'] === $body['parent']
                && ! isset($request['aliases']));
            Event::assertDispatched(ProjectDomainCreated::class, fn (ProjectDomainCreated $event): bool => $event->domain === $domain && $event->type === 'sub');
        }
    }

    /**
     * A name typed in upper case is the lower-case name the Engine stores, for
     * the Engine and for the DNS zone and e-mail domain the event makes.
     */
    public function test_an_addon_domain_in_upper_case_is_created_lower_case(): void
    {
        Event::fake([ProjectDomainCreated::class]);
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake(function (HttpRequest $request) {
            if ($request->method() === 'POST') {
                // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
                return Http::response(['data' => ['id' => 3]]);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            return Http::response(['data' => [['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []]]]);
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'UPPER2.Example.ORG', 'type' => 'addon'])
            ->assertOk();

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request['domain'] === 'upper2.example.org'
            && $request['aliases'] === ['www.upper2.example.org']);
        Event::assertDispatched(ProjectDomainCreated::class, fn (ProjectDomainCreated $event): bool => $event->domain === 'upper2.example.org');
    }

    public function test_the_main_domain_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Defensive (not an Engine shape): the main-domain guard answers 422
        // before any Engine call.
        Http::fake(['engine.example.com/*' => Http::response(['data' => []])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/site1.example.com")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.domain.0', 'Cannot delete main domain');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/domains/site1.example.com'));
    }

    public function test_an_addon_domain_is_still_deleted(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains destroy
            'engine.example.com/api/projects/site1/domains/shop.example.com' => Http::response(['data' => ['id' => 1]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:69 -> domains index (the names kept after the change)
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/shop.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->assertJson(['success' => true]);

        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/domains/shop.example.com'));
    }

    public function test_create_domain_validates_type_and_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'not a domain', 'type' => 'weird'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388
            ->assertJsonValidationErrors(['domain', 'type']);
    }

    /**
     * The Engine refuses a wrong certificate or CA bundle under its
     * own field names (`cert`, `ca`); the dialog marks the field it sent, so the
     * refusal comes back as `certificate` / `cabundle`. `key` stays `key`.
     */
    public function test_an_ssl_install_refusal_names_the_fields_the_dialog_sent(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:515 -> install-ssl-cert
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/install-ssl-cert' => Http::response([
                'message' => 'Invalid certificate/key',
                'errors' => ['cert' => ['Invalid certificate/key'], 'ca' => ['Invalid CA bundle'], 'key' => ['Invalid key']],
            ], 422),
        ]);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => 'site1.example.com',
                'certificate_id' => null,
                'certificate' => 'CERT',
                'key' => 'KEY',
                'cabundle' => 'CA',
            ])
            ->assertStatus(422);

        $this->assertSame(['Invalid certificate/key'], $response->json('errors.certificate'));
        $this->assertSame(['Invalid CA bundle'], $response->json('errors.cabundle'));
        $this->assertSame(['Invalid key'], $response->json('errors.key'));
        $this->assertNull($response->json('errors.cert'));
        $this->assertNull($response->json('errors.ca'));
    }

    public function test_ssl_install_and_order(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:515 -> install-ssl-cert; :524 -> request-ssl-cert
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/install-ssl-cert' => Http::response(['data' => ['domain' => 'site1.example.com']]),
            'engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response(['data' => ['status' => 'requested']]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => 'site1.example.com',
                // The CA always sends the selected provider id, `null` for a
                // custom certificate (SslEditModal.vue:398-404).
                'certificate_id' => null,
                'certificate' => 'CERT',
                'key' => 'KEY',
                'cabundle' => 'CA',
            ])
            ->assertOk();

        Http::assertSent(fn ($request) => $request['cert'] === 'CERT' && $request['key'] === 'KEY' && $request['ca'] === 'CA');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/order", [
                'domain' => 'site1.example.com',
                // The CA sends the chosen provider (SslEditModal.vue:363-366).
                'provider_id' => 1,
            ])
            ->assertOk();

        // Engine: core/routes/api.php:172-173 (PUT install-ssl-cert, POST request-ssl-cert)
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/domains/site1.example.com/request-ssl-cert'));
    }

    /**
     * A certificate the Engine refuses under a shared zone reads the panel's own
     * sentence, without the Engine's `shared_zone_issuance` setting name.
     */
    public function test_a_certificate_refused_under_a_shared_zone_reads_the_panels_sentence(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:511-516 (422, message only; Lib/Ssl/SharedZones.php:96-100)
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response([
                'message' => 'Could not obtain a certificate for site1.example.com: site1.example.com is under example.com, a zone every engine in the fleet issues under and shares one 50-certificate weekly limit on. Set shared_zone_issuance to obtain one anyway, or give the project a domain you own.',
            ], 422),
        ]);

        $response = $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/order", [
                'domain' => 'site1.example.com',
                'provider_id' => 1,
            ])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:406 (the order call's error reaches the toast)
            ->assertJsonPath('message', EngineText::SHARED_ZONE_REFUSED);

        $this->assertStringNotContainsString('shared_zone_issuance', $response->getContent());
    }

    /**
     * A missing or traversing domain on the SSL calls is a `domain` error, not the Engine client's own message about a
     * path segment under `path`, and nothing reaches the Engine.
     */
    public function test_the_ssl_calls_refuse_a_missing_or_traversing_domain_as_a_domain_error(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake();
        $base = "/api/server-accounts/{$application->id}/ssl";
        $pem = "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----";

        $calls = [
            'eligibility, no domain' => ['GET', "{$base}/certificates/eligibility", [], 'The domain field is required.'],
            'installed, traversal' => ['GET', "{$base}/certificate/installed?domain=..", [], 'The domain is not a valid domain name.'],
            'install, traversal' => ['PUT', "{$base}/certificates/install", ['domain' => '../../etc/passwd', 'certificate' => $pem, 'key' => $pem], 'The domain is not a valid domain name.'],
            'order, traversal' => ['POST', "{$base}/certificates/order", ['domain' => '../x.example.com'], 'The domain is not a valid domain name.'],
            'remove, no domain' => ['DELETE', "{$base}/certificates/installed", [], 'The domain field is required.'],
        ];
        foreach ($calls as $name => [$method, $uri, $body, $message]) {
            // CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126 (the dialog's SSL calls: order :379, install :403)
            $response = $this->actingAs($user)->json($method, $uri, $body);
            $response->assertStatus(422);
            $this->assertSame([$message], $response->json('errors.domain'), $name);
            $this->assertNull($response->json('errors.path'), $name);
        }

        Http::assertNothingSent();
    }

    public function test_the_eligibility_reads_the_engines_dry_run_plan(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:509-511 (dry_run → ProjectCertificate::plan, Lib/Ssl/ProjectCertificate.php:94-105)
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response(['data' => [
                'domain' => 'site1.example.com',
                'challenge' => 'http-01',
                'ineligible_reason' => 'site1.example.com is under example.com, a zone every engine in the fleet issues under and shares one 50-certificate weekly limit on. Set shared_zone_issuance to obtain one anyway, or give the project a domain you own.',
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:171 (the dialog asks before its Generate; the v1 SPA adds the check)
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificates/eligibility?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:174 (`issuable`, `reason`: the v1 dialog's notice before Generate)
            ->assertExactJson(['data' => ['issuable' => false, 'reason' => EngineText::SHARED_ZONE_REFUSED]]);

        // Only the plan was asked for: no certificate was ordered.
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/domains/site1.example.com/request-ssl-cert')
            && $request['dry_run'] === true);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && ($request['dry_run'] ?? null) !== true);
    }

    public function test_an_eligible_name_and_an_engine_issuable_flag(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Lib/Ssl/ProjectCertificate.php:94-105 (`ineligible_reason: null` when the name may be certified)
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::sequence()
                ->push(['data' => ['domain' => 'site1.example.com', 'ineligible_reason' => null]])
                ->push(['data' => ['domain' => 'site1.example.com', 'ineligible_reason' => null, 'issuable' => false]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:171 (the dialog asks before its Generate; the v1 SPA adds the check)
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificates/eligibility?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:174 (`issuable`, `reason`: the v1 dialog's notice before Generate)
            ->assertExactJson(['data' => ['issuable' => true, 'reason' => null]]);

        // An `issuable` the Engine sends decides.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:171 (the dialog asks before its Generate; the v1 SPA adds the check)
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificates/eligibility?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:174 (`issuable`, `reason`: the v1 dialog's notice before Generate)
            ->assertExactJson(['data' => ['issuable' => false, 'reason' => null]]);
    }

    public function test_an_engine_that_cannot_answer_leaves_the_eligibility_unknown(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:509-511 (a failed plan read)
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response(['message' => 'boom'], 500),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:171 (the dialog asks before its Generate; the v1 SPA adds the check)
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificates/eligibility?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:174 (`issuable`, `reason`: the v1 dialog's notice before Generate)
            ->assertExactJson(['data' => ['issuable' => null, 'reason' => null]]);
    }

    public function test_the_eligibility_of_a_name_that_is_not_the_projects_is_the_orders_404(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:522-525 (a domain the project does not have, before any plan)
            'engine.example.com/api/projects/site1/domains/foreign.example.com/request-ssl-cert' => Http::response(['message' => 'Domain not found'], 404),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:171 (the dialog asks before its Generate; the v1 SPA adds the check)
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificates/eligibility?domain=foreign.example.com")
            ->assertNotFound()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:406 (a refused check shows the order's own refusal)
            ->assertJsonPath('message', 'Domain not found');
    }

    public function test_ssl_retry_requests_the_certificate_again(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:446 -> request-ssl-cert
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response(['data' => ['status' => 'requested']]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:153
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/retry", ['domain' => 'site1.example.com'])
            ->assertOk();

        // The retry re-requests the same Let's Encrypt certificate.
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/domains/site1.example.com/request-ssl-cert'));
    }

    public function test_the_ssl_event_names_its_broadcast_and_carries_the_project(): void
    {
        $event = new SslCertificateInstalled('user.abc123', ['id' => 5, 'domain' => 'site1.example.com']);

        $this->assertSame('App\\Events\\SslCertificateInstalled', $event->broadcastAs());
        $this->assertSame('private-user.abc123', $event->broadcastOn()->name);
        $this->assertSame(['application' => ['id' => 5, 'domain' => 'site1.example.com']], $event->broadcastWith());
    }

    public function test_installing_a_certificate_tells_the_open_pages_of_the_project(): void
    {
        Event::fake([SslCertificateInstalled::class]);
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:515 -> install-ssl-cert
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/install-ssl-cert' => Http::response(['data' => ['domain' => 'site1.example.com']]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => 'site1.example.com',
                'certificate_id' => null,
                'certificate' => 'CERT',
                'key' => 'KEY',
                'cabundle' => 'CA',
            ])
            ->assertOk();

        Event::assertDispatched(SslCertificateInstalled::class, fn (SslCertificateInstalled $e): bool => $e->application['id'] === $application->id
            && $e->application['domain'] === 'site1.example.com'
            && $e->channel === $user->receivesBroadcastNotificationsOn());
    }

    /**
     * A valid self-signed certificate (`openssl req -x509 -newkey rsa:2048 …`), as EngineTlsTest's.
     */
    private const string INSTALL_PEM = <<<'PEM'
-----BEGIN CERTIFICATE-----
MIIC+jCCAeKgAwIBAgIUDKnDlG73AFCuhJs7CJoH9T34pEUwDQYJKoZIhvcNAQEL
BQAwHTEbMBkGA1UEAwwSZW5naW5lLmV4YW1wbGUuY29tMB4XDTI2MTAxMjEyMDUw
N1oXDTM2MTAwOTEyMDUwN1owHTEbMBkGA1UEAwwSZW5naW5lLmV4YW1wbGUuY29t
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEArzKVC26t0KkbXR3lO/GV
AhVnbV5bUHjjiktMlsImvaAeaHOgDdUQFksEsCL/LB9FffehtgkzNY8WoKzNhps6
QHFfR/FHvKR9KYXB2Adt7KujUmZdJhv4tN8y8BWGYOdoVZggjOHFqg4Lv3RofFOP
X0jkapNCIFrS9QhVWmXxqsDg9joLq0GhCf23JnvLcc6ytKkjt7zZQY/Bm3eigmPM
ihGOCYR5B+h83VG/t4Ik+8Q4d5em6dJJSSUzLiwtIQJnQCSUIYD+zqpsozKyEmGl
H0yO0zrALO5+KBRvCFHzrywtoEZSIR5bh+bTnS/WVMao16FyWwISxUHlbUXLCNak
TQIDAQABozIwMDAdBgNVHQ4EFgQUolS1M1uqMAzEFZfCrzMukFsqpjQwDwYDVR0T
AQH/BAUwAwEB/zANBgkqhkiG9w0BAQsFAAOCAQEAULfe7WxV43EcpWCM17AjkUUP
kDA4C5T3oGDgVTNQkSis5EIB49diLtI6q1z8oJ/I6+aRTw3zs3jG1rhsD3yWskzn
Do79d4xvk8/jugmZhRkmj5M0llpC2tKharVserzj+KZXa4lM9JZA1kYXxNWXzbNH
Cscuyb+IGXZed3zSNayX7qY9brS+Mn748ZE0WNtVxFaM7iC4oW7/e3TUo63mVM8I
niW42HzdD/OrJ4Xo2JzGFkfw2AFYGlWECP7abSmFrxdjocpWKqYtyjqI6RHcg1SU
X+XHoA5TAp7NeZUXPqUamLpaaaJZPRKX1WdEYYe9KekMklTRIDYPNNJzfq1prw==
-----END CERTIFICATE-----
PEM;

    /**
     * The Engine took the install and did not answer in time (cURL 28 after
     * connecting); the domain then carries `$installed`.
     */
    private function fakeSlowInstall(string $installed): void
    {
        Http::fake(function (HttpRequest $request) use ($installed) {
            if (str_ends_with($request->url(), '/install-ssl-cert')) {
                return new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 30002 milliseconds', new Psr7Request('PUT', $request->url()), null, ['errno' => 28, 'connect_time' => 0.002, 'primary_ip' => TestNetwork::PRIVATE_10]));
            }
            if (str_ends_with($request->url(), '/api/projects/site1/domains/site1.example.com/installed-ssl-cert')) {
                // Engine: core/app/Http/Controllers/User/DomainController.php:114 -> installedSslCert (Domain::getSslCertificateInfo)
                return Http::response(['data' => ['certificate' => $installed, 'cabundle' => '', 'common_name' => 'engine.example.com']]);
            }

            return null;
        });
    }

    /**
     * The Engine runs a project's installs one after another, so parallel installs
     * outlast the timeout; a domain that carries the sent certificate after it was installed.
     */
    public function test_an_install_the_engine_finished_after_the_timeout_answers_success(): void
    {
        Event::fake([SslCertificateInstalled::class]);
        $user = User::factory()->create();
        $application = $this->application($user);
        // The Engine stores the PEM with its own line ends.
        $this->fakeSlowInstall(str_replace("\n", "\r\n", self::INSTALL_PEM)."\n");

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => 'site1.example.com',
                'certificate' => self::INSTALL_PEM,
                'key' => 'KEY',
                'cabundle' => '',
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139 (any 2xx: installed)
            ->assertJsonPath('success', true);

        Event::assertDispatched(SslCertificateInstalled::class, fn (SslCertificateInstalled $e): bool => $e->application['id'] === $application->id);
    }

    public function test_an_install_the_engine_did_not_finish_keeps_the_timeout_answer(): void
    {
        Event::fake([SslCertificateInstalled::class]);
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSlowInstall('-----BEGIN CERTIFICATE-----\nAN-OLDER-ONE\n-----END CERTIFICATE-----');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => 'site1.example.com',
                'certificate' => self::INSTALL_PEM,
                'key' => 'KEY',
                'cabundle' => '',
            ])
            ->assertStatus(503)
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:554
            ->assertJsonPath('message', EngineText::SAFE_UNAVAILABLE);

        Event::assertNotDispatched(SslCertificateInstalled::class);
    }

    public function test_an_order_the_engine_issued_at_once_tells_the_open_pages_of_the_project(): void
    {
        Event::fake([SslCertificateInstalled::class]);
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:524 -> request-ssl-cert, which issues the certificate in the call
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:524 -> request-ssl-cert
            'engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response(['data' => ['status' => 'requested']]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:107 -> installedSslCert
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => [
                'common_name' => 'site1.example.com',
                'issuer_name' => 'R11',
                'self_signed' => false,
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/order", [
                'domain' => 'site1.example.com',
                'provider_id' => 1,
            ])
            ->assertOk();

        Event::assertDispatched(SslCertificateInstalled::class, fn (SslCertificateInstalled $e): bool => $e->application['id'] === $application->id);
    }

    public function test_an_order_that_has_not_installed_a_certificate_yet_is_not_broadcast(): void
    {
        Event::fake([SslCertificateInstalled::class]);
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: request-ssl-cert queues the issuance; there is no certificate on the domain yet
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:524 -> request-ssl-cert
            'engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response(['data' => ['status' => 'requested']]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:107 -> installedSslCert (404 when the domain has none)
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['message' => 'No certificate.'], 404),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/order", [
                'domain' => 'site1.example.com',
                'provider_id' => 1,
            ])
            ->assertOk();

        Event::assertNotDispatched(SslCertificateInstalled::class);
    }

    /**
     * A Let's Encrypt order can take longer than an ordinary Engine call (the
     * HTTP-01 validation and the issuance): an Engine that took the call and
     * has not answered in time is still working, so the order is pending, not
     * an error, and the open pages hear `ssl-certificate-installed` once the
     * certificate is there.
     */
    public function test_an_order_the_engine_is_still_working_on_is_pending_and_announced_once_installed(): void
    {
        Event::fake([SslCertificateInstalled::class]);
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $installed = false;
        $timeouts = [];
        Http::fake(function (HttpRequest $request, array $options) use (&$installed, &$timeouts) {
            if (str_ends_with($request->url(), '/request-ssl-cert')) {
                $timeouts[] = $options['timeout'] ?? null;

                // The Engine took the call and did not answer in time (cURL 28 after connecting).
                return new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 50001 milliseconds', new Psr7Request('POST', $request->url()), null, ['errno' => 28, 'connect_time' => 0.002, 'primary_ip' => TestNetwork::PRIVATE_10]));
            }

            return $installed
                // Engine: core/app/Http/Controllers/User/DomainController.php:107 -> installedSslCert
                ? Http::response(['data' => ['common_name' => 'site1.example.com', 'issuer_name' => 'R11', 'self_signed' => false]])
                // Engine: core/app/Http/Controllers/User/DomainController.php:107 -> installedSslCert (404 when the domain has none)
                : Http::response(['message' => 'No certificate.'], 404);
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/order", [
                'domain' => 'site1.example.com',
                'provider_id' => 1,
            ])
            ->assertStatus(202)
        // CA reads: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126 (any 2xx: the order is under way)
            ->assertExactJson(['success' => true, 'pending' => true]);
        $this->assertSame([SslCertificateService::SSL_ORDER_TIMEOUT_SECONDS], $timeouts);

        $watch = null;
        Queue::assertPushed(WatchSslOrderJob::class, function (WatchSslOrderJob $job) use ($application, &$watch): bool {
            $watch = $job;

            return $job->applicationId === $application->id && $job->engineDomain === 'site1.example.com' && $job->check === 1;
        });
        $this->assertInstanceOf(WatchSslOrderJob::class, $watch);

        // Not there yet: the watch looks again later, and nothing is announced.
        $watch->handle(app(SslCertificateService::class));
        Event::assertNotDispatched(SslCertificateInstalled::class);
        Queue::assertPushed(WatchSslOrderJob::class, fn (WatchSslOrderJob $job): bool => $job->check === 2);

        // Installed: the open pages are told, and the watch ends.
        $installed = true;
        (new WatchSslOrderJob($application->id, 'site1.example.com', 2))->handle(app(SslCertificateService::class));
        Event::assertDispatched(SslCertificateInstalled::class, fn (SslCertificateInstalled $e): bool => $e->application['id'] === $application->id);
        Queue::assertNotPushed(WatchSslOrderJob::class, fn (WatchSslOrderJob $job): bool => $job->check === 3);

        // The last check gives up quietly.
        $installed = false;
        (new WatchSslOrderJob($application->id, 'site1.example.com', WatchSslOrderJob::MAX_CHECKS))->handle(app(SslCertificateService::class));
        Queue::assertNotPushed(WatchSslOrderJob::class, fn (WatchSslOrderJob $job): bool => $job->check > WatchSslOrderJob::MAX_CHECKS);
    }

    public function test_an_order_to_an_engine_that_cannot_be_reached_still_fails(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        // Nothing connected (cURL 7): the Engine is down, not slow.
        Http::fake(fn (HttpRequest $request) => new RejectedPromise(new ConnectException('cURL error 7: Failed to connect', new Psr7Request('POST', $request->url()), null, ['errno' => 7, 'connect_time' => 0.0])));

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:126
            ->postJson("/api/server-accounts/{$application->id}/ssl/certificates/order", [
                'domain' => 'site1.example.com',
                'provider_id' => 1,
            ])
            ->assertStatus(503);
        Queue::assertNotPushed(WatchSslOrderJob::class);
    }

    public function test_set_ssl_settings_updates_the_https_redirect(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list; :107 -> installed-ssl-cert
        Http::fake([
            // Defensive (not an Engine shape): an Engine before 2.2.0 has no ssl-check route, the framework answers 404
            'engine.example.com/api/projects/*/domains/*/ssl-check' => Http::response(['message' => 'Not Found'], 404),
            // First GET domains checks membership, the second returns the
            // setting the write just changed (the controller re-reads).
            'engine.example.com/api/projects/site1/domains' => Http::sequence()
                ->push(['data' => [
                    ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['force_https_redirect' => false]],
                ]])
                ->push(['data' => [
                    ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['force_https_redirect' => true]],
                ]]),
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => [
                'certificate' => 'CERT-TEXT',
                'common_name' => 'site1.example.com',
                'issuer_name' => 'R11',
                'not_before' => 1,
                'not_after' => 2,
                'domains' => ['site1.example.com'],
                'self_signed' => false,
                'covers_domain' => true,
            ]]),
            'engine.example.com/api/projects/site1/domains/site1.example.com' => Http::response(['data' => ['domain' => 'site1.example.com']]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:25
            ->putJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com", ['force_https_redirect' => true])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/ForceHttpsCard.vue:18
            ->assertJsonPath('data.force_https_redirect', true)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:14
            ->assertJsonPath('data.certificate_installed', true);

        // Engine: core/app/Http/Requests/DomainUpdateRequest.php:29 -> force_https_redirect boolean
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/site1.example.com')
            && $request['force_https_redirect'] === true);
    }

    public function test_php_version_get_set_and_available_versions(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // PHP version/directives are Engine routes keyed by domain name, not
        // project-scoped (Engine: core/routes/api.php:412-415); the panel first
        // confirms the domain belongs to the project.
        // Engine: core/app/Http/Controllers/DomainController.php:48 -> php-version; :106 -> php-directives; core/app/Http/Controllers/PhpController.php:22 -> available-versions
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-version' => Http::response(['data' => '8.2']),
            'engine.example.com/api/php/available-versions' => Http::response(['data' => ['8.1', '8.2', '8.3']]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:61
            ->getJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-version")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:61
            ->assertJson(['data' => '8.2']);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:72
            ->getJson("/api/server-accounts/{$application->id}/php-versions")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:72
            ->assertJsonPath('data.2', '8.3');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-version", ['php_version' => '8.3'])
            ->assertOk();
    }

    public function test_a_php_version_may_be_a_plesk_handler_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // A Plesk server names its versions by PHP handler, up to `plesk-php84-fpm-dedicated`.
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list; core/app/Http/Controllers/DomainController.php:48 -> php-version
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-version' => Http::response(null, 204),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-version", ['php_version' => 'plesk-php84-fpm-dedicated'])
            ->assertOk();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/php-version') && $request['version'] === 'plesk-php84-fpm-dedicated');
    }

    public function test_php_version_rejects_a_domain_of_another_project(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list

        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/foreign.example.com/php-version", ['php_version' => '8.3'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpVersionModal.vue:108
            ->assertJsonValidationErrors('domain');

        // The global, non-project-scoped Engine route was never called.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/domains/'));
    }

    public function test_php_settings_map_to_the_ca_directive_list(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/DomainController.php:98 -> php-directives
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response(['data' => ['memory_limit' => '256M']]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:85
            ->getJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:86
            ->assertJsonPath('suggested_directives.0', ['directive' => 'memory_limit', 'type' => 'text'])
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:89
            ->assertJsonPath('directives.1', ['directive' => 'upload_max_filesize', 'value' => ''])
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:88
            ->assertJsonPath('modifiable_directives_list', true)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:89
            ->assertJsonPath('directives.0', ['directive' => 'memory_limit', 'value' => '256M'])
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:90
            ->assertJsonPath('custom_directives', true)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:91
            ->assertJsonPath('configurable', true);

        // The CA posts its whole `phpSettings` list of rows
        // (PhpSettingsModal.vue:319-320).
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'memory_limit', 'value' => '512M', 'type' => 'text', 'options' => [], 'editing' => false],
            ])
            ->assertOk();

        // Engine: core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives,
        // core/app/Http/Requests/DomainReplacePhpDirectivesRequest.php -> {settings: map}
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/site1.example.com/php-directives')
            && $request['settings'] === ['memory_limit' => '512M']);
    }

    public function test_php_settings_list_the_guide_settings_and_skip_the_ones_left_empty(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/DomainController.php:98 -> php-directives,
        // a domain that sets nothing answers {}.
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:85
            ->getJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:86
            ->assertJsonPath('suggested_directives.0', ['directive' => 'memory_limit', 'type' => 'text'])
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:89
            ->assertJsonPath('directives', [
                ['directive' => 'memory_limit', 'value' => ''],
                ['directive' => 'upload_max_filesize', 'value' => ''],
                ['directive' => 'post_max_size', 'value' => ''],
                ['directive' => 'max_execution_time', 'value' => ''],
            ]);

        // The dialog posts its whole table; a row the user left empty is a
        // suggestion, not a directive to write.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'memory_limit', 'value' => '', 'type' => 'text', 'options' => [], 'editing' => false],
                ['directive' => 'upload_max_filesize', 'value' => '', 'type' => 'text', 'options' => [], 'editing' => false],
                ['directive' => 'post_max_size', 'value' => '', 'type' => 'text', 'options' => [], 'editing' => false],
                ['directive' => 'max_execution_time', 'value' => '300', 'type' => 'text', 'options' => [], 'editing' => true],
            ])
            ->assertOk();

        // Engine: core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/site1.example.com/php-directives')
            && $request['settings'] === ['max_execution_time' => '300']);
    }

    public function test_php_settings_clearing_a_value_removes_the_directive_from_the_replaced_map(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/DomainController.php:98 -> php-directives,
        // a domain that sets two directives.
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response(['data' => [
                'post_max_size' => '64M',
                'max_execution_time' => '120',
            ]]),
        ]);

        // Clearing a value leaves the directive out of the map. The Engine replaces
        // the whole set (`Php::replaceDomainDirectives`), so the project stops
        // setting it and the server's PHP configuration applies again.
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
        $this->actingAs($user)
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'post_max_size', 'value' => '', 'type' => 'text', 'options' => [], 'editing' => true],
                ['directive' => 'max_execution_time', 'value' => '300', 'type' => 'text', 'options' => [], 'editing' => true],
            ])
            ->assertOk();

        // Engine: core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/site1.example.com/php-directives')
            && $request['settings'] === ['max_execution_time' => '300']);
    }

    /**
     * A directive the panel's own PHP lacks (an extension it does not load, or a
     * name PHP 8 removed, such as `track_errors`) may exist in the domain's PHP;
     * the Engine checks it against the domain's version, so the panel sends it on.
     */
    public function test_php_settings_send_a_directive_the_panel_php_lacks_to_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives (204), after the domains list
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response(null, 204),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
        $this->actingAs($user)
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'track_errors', 'value' => 'On'],
                ['directive' => 'h46c_ext.default_socket', 'value' => '/tmp/x.sock'],
            ])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/site1.example.com/php-directives')
            && $request['settings'] === ['track_errors' => 'On', 'h46c_ext.default_socket' => '/tmp/x.sock']);
    }

    /** A name the domain's PHP does not know is the Engine's `unknown_field` refusal, passed on under its field. */
    public function test_php_settings_pass_on_the_engine_refusal_of_an_unknown_directive(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $reason = '`not_a_php_directive` is not a PHP directive; PHP would ignore it. Check the name, for example memory_limit.';
        // Engine: core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives (422 from PhpDirectiveValues::refuseUnknownNames), after the domains list
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response([
                'message' => $reason,
                'errors' => ['settings.not_a_php_directive' => [$reason]],
                'problems' => [['field' => 'settings.not_a_php_directive', 'code' => 'unknown_field', 'message' => $reason]],
            ], 422),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
        $this->actingAs($user)
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'not_a_php_directive', 'value' => '1'],
            ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsModal.vue:381 (the message and the field errors)
            ->assertJsonPath('message', $reason)
            ->assertJsonPath('errors', ['settings.not_a_php_directive' => [$reason]]);
    }

    /** A name that cannot be a directive at all keeps the panel's own refusal and never reaches the Engine. */
    public function test_php_settings_reject_a_name_that_cannot_be_a_directive(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
        ]])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
        $this->actingAs($user)
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'memory_limit=1 auto_prepend_file', 'value' => '1'],
            ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsModal.vue:381 (key 0 shows the message alone)
            ->assertJsonPath('errors.0.0', 'Invalid PHP directive: memory_limit=1 auto_prepend_file.');

        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/php-directives'));
    }

    public function test_php_settings_pass_on_the_engine_reason_for_a_script_path_outside_the_project(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The Engine refuses a script outside the project, naming the
        // customer's value and an example as the project's PHP sees it.
        $reason = 'auto_prepend_file: "/etc/passwd" is not a valid value. It takes a PHP file inside the project, '
            .'as its PHP sees it (/var/www/public_html/prepend.php), or an empty value.';
        // Engine: core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives (422 from PhpDirectiveValues), after the domains list
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response([
                'message' => $reason,
                'errors' => ['settings.auto_prepend_file' => [$reason]],
            ], 422),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'auto_prepend_file', 'value' => '/etc/passwd'],
            ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsModal.vue:381 (the message and the field errors)
            ->assertJsonPath('message', $reason)
            ->assertJsonPath('errors', ['settings.auto_prepend_file' => [$reason]]);
    }

    public function test_php_settings_keep_the_generic_text_when_the_engine_reason_names_other_internals(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // A refusal that names a home path the customer did not type is still hidden.
        $reason = 'auto_prepend_file: "/var/www/x.php" is not readable in /home/site1/.panelalpha/php.';
        // Engine: core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives (422 from PhpDirectiveValues), after the domains list
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response([
                'message' => $reason,
                'errors' => ['settings.auto_prepend_file' => [$reason]],
            ], 422),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'auto_prepend_file', 'value' => '/var/www/x.php'],
            ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsModal.vue:381 (the message)
            ->assertJsonPath('message', 'The Engine rejected the request.');
    }

    public function test_php_settings_reject_a_value_with_a_line_break_in_the_panel_words(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
        ]])]);

        // The guide quotes the message the panel answers for a value with a line break (cron-and-php.md,
        // Troubleshooting): the CA shows the first message of the `errors` bag, so the rule carries the words.
        // The key is the row of the posted list (`0.value`), which dot-notation cannot address unescaped.
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
        $response = $this->actingAs($user)
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'memory_limit', 'value' => "1\n2"],
            ])
            ->assertStatus(422);

        $this->assertSame(['Invalid directive value.'], $response->json('errors')['0.value'] ?? null);

        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/php-directives'));
    }

    /**
     * A container (dind) project runs PHP from its own image, so
     * the Engine refuses the domain PHP version/directives with 422
     * (`DomainPhpVersion::ensurePhpHosting`, `Php::requirePhpHosting`). The panel
     * answers the same 422 before any Engine call.
     */
    private function container(Application $application): Application
    {
        $application->update(['engine_payload' => array_merge($application->engine_payload ?? [], [
            'details' => ['template' => 'dind'],
        ])]);

        return $application->fresh();
    }

    public function test_php_version_change_is_refused_on_a_container_project_without_an_engine_call(): void
    {
        $user = User::factory()->create();
        $application = $this->container($this->application($user));

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-version", ['php_version' => '8.3'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpVersionModal.vue:108 (the modal shows the error)
            // Keyed by the field the request sends, so a form or an API caller can put it next to `php_version`.
            ->assertJsonPath('errors.php_version.0', 'The PHP version applies only to PHP hosting projects. A dind project runs PHP from its own image; set it there.')
            ->assertJsonMissingPath('errors.version');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/php-version'));
    }

    public function test_php_settings_read_is_refused_on_a_container_project_without_an_engine_call(): void
    {
        $user = User::factory()->create();
        $application = $this->container($this->application($user));

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:85
            ->getJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsCard.vue:93 (the card alerts and disables Manage)
            ->assertJsonPath('errors.project.0', 'Custom PHP INI settings apply only to PHP hosting projects. A dind project runs PHP from its own image; set php.ini there.');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/php-directives'));
    }

    public function test_php_settings_write_is_refused_on_a_container_project_without_an_engine_call(): void
    {
        $user = User::factory()->create();
        $application = $this->container($this->application($user));

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [
                ['directive' => 'memory_limit', 'value' => '512M'],
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsModal.vue:381 (the modal shows the error)
            ->assertJsonPath('errors.project.0', 'Custom PHP INI settings apply only to PHP hosting projects. A dind project runs PHP from its own image; set php.ini there.');

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/php-directives'));
    }

    public function test_installed_ssl_certificate_is_presented_in_the_old_six_key_shape(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // CA reads `self_signed`, `name_match` (apis/Hosting.js:25-39,
        // views/hosting/Domains.vue:507); the old getInstalledCertificate
        // returned exactly six keys (ServerAccount/SslController.php:60-83).
        // The domain must be one of the project's (old `findDomain`).
        // Engine: core/routes/api.php:166 -> DomainController::installedSslCert -> SslCertificateResource
        // (core/app/System/Project/Domain.php:285-305: certificate, common_name, issuer_name,
        // domains, covers_domain, self_signed).
        // Engine: core/app/Http/Controllers/User/DomainController.php:106 -> installed-ssl-cert
        Http::fake([
            // Defensive (not an Engine shape): an Engine before 2.2.0 has no ssl-check route, the framework answers 404
            'engine.example.com/api/projects/*/domains/*/ssl-check' => Http::response(['message' => 'Not Found'], 404),
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => [
                'certificate' => 'CERT-TEXT',
                'cabundle' => 'CA',
                'common_name' => 'site1.example.com',
                'issuer_name' => "Let's Encrypt",
                'issuer_common_name' => 'R11',
                'not_before' => 1700000000,
                'not_after' => 1800000000,
                'domains' => ['site1.example.com', 'www.site1.example.com'],
                'self_signed' => false,
                'covers_domain' => true,
            ]]),
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
        ]);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=site1.example.com")
            ->assertOk();

        // The old six keys first, then the Engine's validity verdict.
        $this->assertSame(
            ['id', 'issuer_name', 'not_before', 'not_after', 'self_signed', 'name_match', 'status', 'valid', 'chain_trusted', 'expires_at', 'days_remaining'],
            array_keys($response->json('data')),
        );
        $this->assertSame('', $response->json('data.id'));
// CA: src/frontend/client-area/src/entities/ssl/ui/ssl-status.ts:80
        $this->assertSame("Let's Encrypt", $response->json('data.issuer_name'));
        $this->assertSame(1700000000, $response->json('data.not_before'));
        $this->assertSame(1800000000, $response->json('data.not_after'));
// CA: src/frontend/client-area/src/entities/ssl/ui/ssl-status.ts:74
        $this->assertFalse($response->json('data.self_signed'));
// CA: src/frontend/client-area/src/entities/ssl/ssl-order-status.ts:55
        $this->assertTrue($response->json('data.name_match'));
    }

    public function test_installed_ssl_certificate_keeps_the_raw_issuer_for_a_self_signed_cert(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The installed route never applied the old 'Self Signed' label
        // (ServerAccount/SslController.php:60-83); the raw issuer is kept.
        // Engine: core/app/Http/Controllers/User/DomainController.php:106 -> installed-ssl-cert
        Http::fake([
            // Defensive (not an Engine shape): an Engine before 2.2.0 has no ssl-check route, the framework answers 404
            'engine.example.com/api/projects/*/domains/*/ssl-check' => Http::response(['message' => 'Not Found'], 404),
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => [
                'certificate' => 'CERT-TEXT',
                'common_name' => 'site1.example.com',
                'issuer_name' => 'site1.example.com',
                'issuer_common_name' => 'site1.example.com',
                'not_before' => 1,
                'not_after' => 2,
                'domains' => ['site1.example.com'],
                'self_signed' => true,
                'covers_domain' => true,
            ]]),
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/ssl-status.ts:7
            ->assertJsonPath('data.self_signed', true)
// CA reads: src/frontend/client-area/src/entities/ssl/security-ssl.ts:17
            ->assertJsonPath('data.issuer_name', 'site1.example.com');
    }

    public function test_installed_ssl_certificate_reads_a_domain_named_in_upper_case(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:106 -> installed-ssl-cert
        Http::fake([
            // Defensive (not an Engine shape): an Engine before 2.2.0 has no ssl-check route, the framework answers 404
            'engine.example.com/api/projects/*/domains/*/ssl-check' => Http::response(['message' => 'Not Found'], 404),
            // Engine: core/app/Http/Controllers/User/DomainController.php:106 -> SslCertificateResource
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => [
                'certificate' => 'CERT-TEXT',
                'common_name' => 'site1.example.com',
                'issuer_name' => 'site1.example.com',
                'not_before' => 1,
                'not_after' => 2,
                'domains' => ['site1.example.com'],
                'self_signed' => true,
                'covers_domain' => true,
            ]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list (names kept in lower case)
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
        ]);

        // The install route takes the name in any case; the read did not find it.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=SITE1.Example.COM")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/ssl-status.ts:7
            ->assertJsonPath('data.self_signed', true);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/domains/site1.example.com/installed-ssl-cert'));
    }

    public function test_the_detected_ssl_certificate_takes_the_domain_in_any_case_as_the_installed_one(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            'engine.example.com/api/projects/site1/domains/site1.example.com/ssl-check' => Http::response(['data' => $this->engineSslCheck('site1.example.com')]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list (names kept in lower case)
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=SITE1.Example.COM")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->assertJsonPath('data.status', 'trusted');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/domains/site1.example.com/ssl-check'));
    }

    public function test_installed_ssl_certificate_rejects_a_foreign_domain_with_the_old_422(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Old `getInstalledCertificate` threw the verbatim 'Invalid domain'
        // (ServerAccount/SslController.php:58-62,
        // resources/lang/en/api/custom_validation.php:15), keyed by `domain`
        // as the detected certificate's refusal is.
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=foreign.example.com")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:406
            ->assertJsonPath('errors.domain.0', 'Invalid domain');
    }

    public function test_ssl_settings_labels_a_self_signed_certificate(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Old showDomainSettings overwrote the issuer with the translated
        // 'Self Signed' when the certificate was self-signed
        // (ServerAccount/SslController.php:339-341,
        // resources/lang/en/api/general.php:12).
        // Engine: core/app/Http/Controllers/User/DomainController.php:106 -> installed-ssl-cert
        Http::fake([
            // Defensive (not an Engine shape): an Engine before 2.2.0 has no ssl-check route, the framework answers 404
            'engine.example.com/api/projects/*/domains/*/ssl-check' => Http::response(['message' => 'Not Found'], 404),
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => [
                'certificate' => 'CERT-TEXT',
                'common_name' => 'site1.example.com',
                'issuer_name' => 'site1.example.com',
                'issuer_common_name' => 'site1.example.com',
                'not_before' => 1,
                'not_after' => 2,
                'domains' => ['site1.example.com'],
                'self_signed' => true,
                'covers_domain' => true,
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:19
            ->getJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:13
            ->assertJsonPath('data.certificate.self_signed', true)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:13
            ->assertJsonPath('data.certificate.issuer_name', 'Self-Signed');
    }

    public function test_ssl_settings_answers_404_for_a_foreign_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Old `whereHas('domains')->findOrFail` answered 404
        // (ServerAccount/SslController.php:314-320).
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:19
            ->getJson("/api/server-accounts/{$application->id}/ssl/settings/foreign.example.com")
            ->assertNotFound();
    }

    public function test_set_ssl_settings_answers_404_for_a_foreign_domain_before_any_engine_call(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Mutating SSL routes check membership before any Engine write (old
        // `whereHas()->findOrFail`, ServerAccount/SslController.php:314-320).
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:25
            ->putJson("/api/server-accounts/{$application->id}/ssl/settings/foreign.example.com", ['force_https_redirect' => true])
            ->assertStatus(404);

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/domains/'));
    }

    /**
     * Like the other domain writes, a forced-HTTPS toggle that timed out is judged by
     * the Engine's list; a value the list does not show keeps the timeout answer.
     */
    public function test_a_forced_https_toggle_the_engine_applied_after_the_timeout_succeeds(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $forced = true;
        Http::fake(function (HttpRequest $request) use (&$forced) {
            if ($request->method() === 'PUT') {
                return self::answeredTooSlowly($request);
            }
            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH) ?: '', '/projects/site1/domains')) {
                // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
                return Http::response(['data' => [
                    ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['force_https_redirect' => $forced]],
                ]]);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> any other call is not this test's (404)
            return Http::response(['message' => 'Not found'], 404);
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:25
            ->putJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com", ['force_https_redirect' => true])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/ForceHttpsCard.vue:18
            ->assertJsonPath('data.force_https_redirect', true);

        // The list still shows the old value: the outcome is unknown, so the timeout stands.
        $forced = false;
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:25
            ->putJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com", ['force_https_redirect' => true])
            ->assertStatus(503);
    }

    public function test_ssl_settings_presents_the_certificate_and_the_shared_instances(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The old showDomainSettings returned the same certificate object plus
        // the applications on the account sharing the domain
        // (ServerAccount/SslController.php:318-342); CA reads
        // `sslInfo.domain_shared_instances` at views/instance/advanced/Security.vue:371.
        $other = Application::query()->create([
            'engine_id' => 1,
            'engine_username' => 'site1-copy',
            'domain' => 'site1.example.com',
            'name' => 'Shared site',
            'status' => 'active',
        ]);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list; :107 -> installed-ssl-cert
        Http::fake([
            // Defensive (not an Engine shape): an Engine before 2.2.0 has no ssl-check route, the framework answers 404
            'engine.example.com/api/projects/*/domains/*/ssl-check' => Http::response(['message' => 'Not Found'], 404),
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['force_https_redirect' => true]],
            ]]),
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => [
                'certificate' => 'CERT-TEXT',
                'common_name' => 'site1.example.com',
                'issuer_name' => 'R11',
                'issuer_common_name' => 'R11',
                'not_before' => 1,
                'not_after' => 2,
                'domains' => ['site1.example.com'],
                'self_signed' => false,
                'covers_domain' => true,
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:19
            ->getJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:14
            ->assertJsonPath('data.certificate_installed', true)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/ForceHttpsCard.vue:12
            ->assertJsonPath('data.can_https_redirect', true)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/ForceHttpsCard.vue:18
            ->assertJsonPath('data.force_https_redirect', true)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:13
            ->assertJsonPath('data.certificate.name_match', true)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:13
            ->assertJsonPath('data.certificate.certificate_text', 'CERT-TEXT')
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security-settings.ts:21
            ->assertJsonPath('data.domain_shared_instances.0.id', $application->id)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security-settings.ts:21
            ->assertJsonPath('data.domain_shared_instances.1.id', $other->id)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security-settings.ts:21
            ->assertJsonPath('data.domain_shared_instances.1.name', 'Shared site')
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security-settings.ts:21
            ->assertJsonPath('data.domain_shared_instances.1.url', 'https://site1.example.com');
    }

    public function test_ssl_settings_shared_instances_exclude_projects_on_another_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The old showDomainSettings listed the account's applications on the
        // same domain only (ServerAccount/SslController.php:318-327): a
        // same-user project on another domain must not leak into
        // `domain_shared_instances`.
        Application::query()->create([
            'engine_id' => 1,
            'engine_username' => 'site2',
            'domain' => 'site2.example.com',
            'name' => 'Other site',
            'status' => 'active',
        ]);

        Http::fake([
            // Defensive (not an Engine shape): an Engine before 2.2.0 has no ssl-check route, the framework answers 404
            'engine.example.com/api/projects/*/domains/*/ssl-check' => Http::response(['message' => 'Not Found'], 404),
            // Engine: core/app/Http/Resources/DomainResource.php:13-33 -> {id, domain, type, details}
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
            // Engine: core/app/System/Project/Domain.php:313-332 -> certificate, common_name, issuer_name, domains, covers_domain, self_signed
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => [
                'certificate' => 'CERT-TEXT',
                'common_name' => 'site1.example.com',
                'issuer_name' => 'R11',
                'not_before' => 1,
                'not_after' => 2,
                'domains' => ['site1.example.com'],
                'self_signed' => false,
                'covers_domain' => true,
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:19
            ->getJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security-settings.ts:21
            ->assertJsonCount(1, 'data.domain_shared_instances')
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security-settings.ts:21
            ->assertJsonPath('data.domain_shared_instances.0.id', $application->id);
    }

    public function test_ssl_settings_excludes_shared_instances_from_another_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // A same-domain project on another Engine is a different hosting
        // account and must not leak into this account's list (old filtered by
        // server_account_id, ServerAccount/SslController.php:318-327).
        Application::query()->create([
            'engine_id' => 2,
            'engine_username' => 'other-engine',
            'domain' => 'site1.example.com',
            'name' => 'Other engine',
            'status' => 'active',
        ]);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list; :107 -> installed-ssl-cert
        Http::fake([
            // Defensive (not an Engine shape): an Engine before 2.2.0 has no ssl-check route, the framework answers 404
            'engine.example.com/api/projects/*/domains/*/ssl-check' => Http::response(['message' => 'Not Found'], 404),
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => [
                'certificate' => 'CERT-TEXT',
                'common_name' => 'site1.example.com',
                'issuer_name' => 'R11',
                'not_before' => 1,
                'not_after' => 2,
                'domains' => ['site1.example.com'],
                'self_signed' => false,
                'covers_domain' => true,
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:19
            ->getJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security-settings.ts:21
            ->assertJsonCount(1, 'data.domain_shared_instances')
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security-settings.ts:21
            ->assertJsonPath('data.domain_shared_instances.0.id', $application->id);
    }

    public function test_ssl_settings_reads_the_mirror_without_syncing(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The Security page polls this route; visibility is the mirror read
        // `forUser($user, refresh: false)` – never an inline sync, or every
        // poll would block on GET /projects/all.
        Cache::flush();
        $this->rememberNoSelfProject();
        EngineSyncState::query()->delete();

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list; :120 -> SSL certificate not found
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['message' => 'SSL certificate not found'], 404),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:19
            ->getJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com")
            ->assertOk();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/projects/all'));
    }

    public function test_usage_maps_the_engine_summary_to_the_ca_shape(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Bare JSON from the Engine (core/routes/api.php:157) in the shape
        // Lib/Usage/ProjectUsage::summary() returns: `storage.usage.maximum`
        // are **MB** (ProjectUsage.php:44-46 -> FileManager::diskUsage()
        // `du -sm`; User::getDiskSpaceLimit() MB, -1 = unlimited). The CA reads
        // `disk_usage` in **bytes** with null for unlimited
        // (Summary.vue:157; old PanelAlpha/Account.php:385-391).
        // Engine: core/app/Http/Controllers/User/UsageController.php:33 -> getUsage
        Http::fake(['engine.example.com/api/projects/site1/usage' => Http::response([
            'storage' => ['usage' => 123, 'maximum' => 10240],
            'logs' => ['usage' => 0, 'maximum' => null],
            'bandwidth' => ['usage' => 123, 'maximum' => null],
            'addon_domains' => ['usage' => 1, 'maximum' => null],
            'subdomains' => ['usage' => 2, 'maximum' => null],
            'ftp_accounts' => ['usage' => 3, 'maximum' => null],
            'sftp_accounts' => ['usage' => 0, 'maximum' => null],
            'mysql_databases' => ['usage' => 1, 'maximum' => 5],
        ])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/hosting-account/plan-usage.api.ts:13
            ->getJson("/api/server-accounts/{$application->id}/usage")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:8
            ->assertJsonPath('data.disk_usage.usage', 123 * 1024 * 1024)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:9
            ->assertJsonPath('data.disk_usage.maximum', 10240 * 1024 * 1024)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:8
            ->assertJsonPath('data.bandwidth.usage', 123)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:8
            ->assertJsonPath('data.ftp_accounts.usage', 3)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:9
            ->assertJsonPath('data.mysql_databases.maximum', 5)
            // Metrics the Engine has none of are placeholders, not missing keys.
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:8
            ->assertJsonPath('data.aliases.usage', 0)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:9
            ->assertJsonPath('data.aliases.maximum', null)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:8
            ->assertJsonPath('data.email_accounts.usage', 0)
// instances: the committed Client Area does not read usage.instances from the usage summary.
            // Engine-only keys are dropped.
            ->assertJsonMissingPath('data.storage')
            ->assertJsonMissingPath('data.logs')
// CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:60
            ->assertJsonPath('supported_metrics.bandwidth', true)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:13
            ->assertJsonPath('supported_metrics.ftp_accounts', true)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:13
            ->assertJsonPath('supported_metrics.mysql_databases', true)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:13
            ->assertJsonPath('supported_metrics.aliases', false)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:64
            ->assertJsonPath('supported_metrics.email_accounts', false)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:54
            ->assertJsonPath('supported_metrics.email_storage', false);
    }

    public function test_usage_carries_the_projects_container_limits_and_latest_sample(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', [
            'usage' => ['cpu_percent' => 37.5, 'memory_bytes' => 268435456, 'memory_limit_bytes' => 536870912, 'sampled_at' => '2026-11-17T09:59:00Z'],
            'disk' => ['total_bytes' => 2048, 'limit_bytes' => 4096, 'measured_at' => '2026-11-17T09:45:00Z'],
            'config' => ['memory_limit' => 512, 'cpu_limit' => 1.5, 'disk_space_limit' => 10240],
        ]);
        $this->fakeEngineUsage();

        // CA: src/frontend/client-area/src/entities/hosting-account/plan-usage.api.ts:13
        $resources = $this->actingAs($user)->getJson("/api/server-accounts/{$application->id}/usage")->assertOk()->json('resources');

        // The project page's `resources` block (ProjectResourcesPayloadTest), read by My Plans > Usage
        // (src/frontend/client-area/src/entities/hosting-account/ui/PlanUsageModal.vue).
        $this->assertSame(['cpu_percent' => 37.5, 'memory_bytes' => 268435456, 'memory_limit_bytes' => 536870912, 'sampled_at' => '2026-11-17T09:59:00Z'], $resources['usage']);
        $this->assertSame(['total_bytes' => 2048, 'limit_bytes' => 4096, 'measured_at' => '2026-11-17T09:45:00Z'], $resources['disk']);
        $this->assertSame(512, $resources['limits']['memory_limit']);
        $this->assertSame(1.5, $resources['limits']['cpu_limit']);
        $this->assertSame(10240, $resources['limits']['disk_space_limit']);
    }

    /**
     * @param  array<string, array{usage: int|null, maximum: int|null}>|null  $email
     */
    private function bindEmailUsage(?array $email): void
    {
        $this->app->instance(ServiceEmailUsage::class, new class($email) implements ServiceEmailUsage
        {
            public function __construct(private readonly ?array $email) {}

            public function usage(HostingService $service): ?array
            {
                return $this->email;
            }
        });
    }

    private function fakeEngineUsage(): void
    {
        // Engine: core/app/Http/Controllers/User/UsageController.php:33 -> getUsage
        Http::fake(['engine.example.com/api/projects/site1/usage' => Http::response([
            'storage' => ['usage' => 1, 'maximum' => -1],
            'mysql_databases' => ['usage' => 1, 'maximum' => 5],
        ])]);
    }

    public function test_community_reports_no_e_mail_usage(): void
    {
        $this->assertInstanceOf(NoServiceEmailUsage::class, $this->app->make(ServiceEmailUsage::class));
    }

    public function test_usage_takes_the_e_mail_figures_from_the_services_e_mail_server(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngineUsage();
        $this->bindEmailUsage([
            'email_accounts' => ['usage' => 3, 'maximum' => 10],
            'forwarders' => ['usage' => 2, 'maximum' => null],
            'email_storage' => ['usage' => 1048576, 'maximum' => null],
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/hosting-account/plan-usage.api.ts:13
            ->getJson("/api/server-accounts/{$application->id}/usage")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:64
            ->assertJsonPath('data.email_accounts', ['usage' => 3, 'maximum' => 10])
            ->assertJsonPath('data.forwarders', ['usage' => 2, 'maximum' => null])
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:54
            ->assertJsonPath('data.email_storage', ['usage' => 1048576, 'maximum' => null])
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:108
            ->assertJsonPath('data.mysql_databases', ['usage' => 1, 'maximum' => 5])
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:64
            ->assertJsonPath('supported_metrics.email_accounts', true)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:54
            ->assertJsonPath('supported_metrics.email_storage', true);
    }

    public function test_e_mail_storage_is_supported_only_when_the_server_reports_it(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngineUsage();
        // An e-mail server that could not be read still counts as present.
        $this->bindEmailUsage([]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/hosting-account/plan-usage.api.ts:13
            ->getJson("/api/server-accounts/{$application->id}/usage")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:64
            ->assertJsonPath('data.email_accounts', ['usage' => 0, 'maximum' => null])
            ->assertJsonMissingPath('data.email_storage')
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:64
            ->assertJsonPath('supported_metrics.email_accounts', true)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:54
            ->assertJsonPath('supported_metrics.email_storage', false);
    }

    public function test_unlimited_storage_is_null_in_bytes(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine `-1` = unlimited (User::getRealFtpAccountQuota()); the CA reads
        // null (old PanelAlpha/Account.php:389-391).
        // Engine: core/app/Http/Controllers/User/UsageController.php:33 -> getUsage
        Http::fake(['engine.example.com/api/projects/site1/usage' => Http::response([
            'storage' => ['usage' => 5, 'maximum' => -1],
            'bandwidth' => ['usage' => 0, 'maximum' => null],
        ])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/hosting-account/plan-usage.api.ts:13
            ->getJson("/api/server-accounts/{$application->id}/usage")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:8
            ->assertJsonPath('data.disk_usage.usage', 5 * 1024 * 1024)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:9
            ->assertJsonPath('data.disk_usage.maximum', null)
// CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.ts:9
            ->assertJsonPath('data.bandwidth.maximum', null);
    }

    /**
     * Engine 2.2.0 answers every unlimited `maximum` as -1 (older Engines answer
     * bandwidth as -1048576); null means the limit was never set. The CA shows `∞`
     * only for a null maximum (Summary.vue:321 → `usage.*.maximum`).
     *
     * @return array<string, array{mixed, int|null, int|null}>
     */
    public static function engineLimits(): array
    {
        return [
            'unlimited (-1, Engine 2.2.0)' => [-1, null, null],
            'unlimited bandwidth before 2.2.0' => [-1048576, null, null],
            'never set (null)' => [null, null, null],
            'a real limit' => [7, 7 * 1024 * 1024, 7],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('engineLimits')]
    public function test_every_negative_engine_maximum_is_unlimited(mixed $engine, ?int $diskBytes, ?int $other): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Lib/Usage/ProjectUsage.php:44 -> summary (every maximum -1 when unlimited on 2.2.0)
        Http::fake(['engine.example.com/api/projects/site1/usage' => Http::response([
            'storage' => ['usage' => 5, 'maximum' => $engine],
            'logs' => ['usage' => 0, 'maximum' => null],
            'bandwidth' => ['usage' => 0, 'maximum' => $engine],
            'addon_domains' => ['usage' => 1, 'maximum' => $engine],
            'subdomains' => ['usage' => 2, 'maximum' => $engine],
            'ftp_accounts' => ['usage' => 3, 'maximum' => $engine],
            'sftp_accounts' => ['usage' => 0, 'maximum' => $engine],
            'mysql_databases' => ['usage' => 1, 'maximum' => $engine],
        ])]);

        $data = $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/hosting-account/plan-usage.api.ts:13
            ->getJson("/api/server-accounts/{$application->id}/usage")
            ->assertOk()
            ->json('data');

        // CA reads: src/frontend/client-area/src/entities/hosting-account/plan-usage.api.ts:13 (usage.*.maximum)
        $this->assertSame($diskBytes, $data['disk_usage']['maximum']);
        foreach (['bandwidth', 'addon_domains', 'subdomains', 'ftp_accounts', 'sftp_accounts', 'mysql_databases'] as $metric) {
            $this->assertSame($other, $data[$metric]['maximum'], $metric);
        }
    }

    /**
     * A fake Engine for the switch: the task list, the domains list, the
     * tunnels of a domain, the one domain PUT, the WordPress search-replace and
     * nothing else.
     *
     * @param  list<array<string, mixed>>  $domains
     * @param  list<\Illuminate\Http\Client\Request>  $writes
     * @param  list<array<string, mixed>>  $tunnels
     * @param  list<string>  $busy  the projects the Engine has a running task of
     */
    private function fakeSwitchEngine(array $domains, array &$writes, mixed $answer = null, array $tunnels = [], array $busy = []): void
    {
        Http::fake(function (HttpRequest $request) use ($domains, &$writes, $answer, $tunnels, $busy) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();

            if (str_ends_with($path, '/tasks') && $method === 'GET') {
                // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index
                return Http::response(['data' => in_array($request['username'] ?? null, $busy, true) ? [['id' => 42, 'status' => 'running']] : []]);
            }

            if (str_ends_with($path, '/tunnels') && $method === 'GET') {
                // Engine: core/app/Http/Controllers/User/TunnelController.php:60 -> TunnelController::index
                return Http::response(['data' => $tunnels]);
            }

            if (str_ends_with($path, '/projects/site1/domains') && $method === 'GET') {
                // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
                return Http::response(['data' => $domains]);
            }
            if (str_ends_with($path, '/projects/site1/wp/search-replace') && $method === 'POST') {
                // Engine: core/app/Http/Controllers/User/Wp/WpSearchReplaceController.php:68 -> WpSearchReplaceController::run
                return Http::response(['data' => ['search' => 'main.example.com', 'replacement' => 'shop.example.com', 'message' => 'Success: 4 replacements.']]);
            }

            $writes[] = $request;
            if (str_contains($path, '/projects/site1/domains/') && $method === 'PUT') {
                // Engine: core/app/Http/Controllers/User/DomainController.php:370 -> DomainController::update
                return $answer ?? Http::response(['data' => ['domain' => basename($path), 'type' => 'main'], 'reload_pending' => false, 'redeploy_task' => null]);
            }

            throw new \LogicException("Unexpected Engine call: {$method} {$path}");
        });
    }

    /** @return list<array<string, mixed>> */
    private static function switchDomains(string $targetRoot = '/shop.example.com/public_html', bool $redirect = false): array
    {
        return [
            ['id' => 1, 'domain' => 'main.example.com', 'type' => 'main', 'details' => [
                'document_root' => '/main.example.com/public_html',
                'redirect_enabled' => false,
                'force_https_redirect' => true,
            ]],
            ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => [
                'document_root' => $targetRoot,
                'redirect_enabled' => $redirect,
                'redirect_url' => $redirect ? 'https://main.example.com' : null,
                'force_https_redirect' => false,
            ]],
        ];
    }

    /**
     * One Engine call: the addon becomes main on the site's root and loses its
     * redirect, and the old main stays an addon untouched.
     */
    public function test_set_as_primary_is_one_engine_call(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        Event::fake([ProjectDomainChanged::class]);

        $writes = [];
        $this->fakeSwitchEngine(self::switchDomains(redirect: true), $writes);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->assertJsonPath('success', true);

        $this->assertCount(1, $writes);
        $this->assertSame('PUT', $writes[0]->method());
        $this->assertStringEndsWith('/projects/site1/domains/shop.example.com', (string) parse_url($writes[0]->url(), PHP_URL_PATH));
        $this->assertSame(['main' => true, 'document_root' => '/main.example.com/public_html', 'redirect_enabled' => false], $writes[0]->data());

        $application->refresh();
        $this->assertSame('shop.example.com', $application->domain);
        $this->assertSame('shop.example.com', $application->engine_payload['domain'] ?? null);
        Event::assertDispatched(ProjectDomainChanged::class, fn (ProjectDomainChanged $e): bool => $e->application->is($application)
            && $e->oldDomain === 'main.example.com'
            && $e->newDomain === 'shop.example.com');
        Queue::assertNotPushed(WatchDeployJob::class);
    }

    /** The old main domain stays on the project as an addon, so the event says it was kept. */
    public function test_set_as_primary_keeps_the_old_main_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        Event::fake([ProjectDomainChanged::class]);
        $writes = [];
        $this->fakeSwitchEngine(self::switchDomains(), $writes);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertOk();

        Event::assertDispatched(ProjectDomainChanged::class, fn (ProjectDomainChanged $e): bool => $e->oldDomain === 'main.example.com'
            && $e->oldDomainKept);
    }

    /** The project is opened over HTTPS on its main domain, which a domain with SSL turned off does not serve. */
    public function test_set_as_primary_refuses_a_domain_with_ssl_turned_off(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Event::fake([ProjectDomainChanged::class]);
        $domains = self::switchDomains();
        $domains[1]['details']['ssl_disabled'] = true;
        $writes = [];
        $this->fakeSwitchEngine($domains, $writes);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary");

        $response->assertStatus(422);
        $this->assertSame([EnginePrimaryDomainSwitch::SSL_OFF_REFUSAL], $response->json('errors.domain'));
        $this->assertSame([], $writes);
        Event::assertNotDispatched(ProjectDomainChanged::class);
    }

    /** Domain names compare without case: an upper-case spelling names the same addon. */
    public function test_set_as_primary_takes_an_upper_case_spelling_of_the_addon(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        Event::fake([ProjectDomainChanged::class]);
        $writes = [];
        $this->fakeSwitchEngine(self::switchDomains(), $writes);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/SHOP.Example.COM/set-as-primary")
            ->assertOk();

        $this->assertCount(1, $writes);
        $this->assertStringEndsWith('/projects/site1/domains/shop.example.com', (string) parse_url($writes[0]->url(), PHP_URL_PATH));
        $this->assertSame('shop.example.com', $application->refresh()->domain);
        Event::assertDispatched(ProjectDomainChanged::class, fn (ProjectDomainChanged $e): bool => $e->newDomain === 'shop.example.com');
    }

    /**
     * A switch the Engine's list shows after a slow answer is done; a retry
     * would swap the domains again.
     */
    public function test_set_as_primary_the_engine_applied_after_the_timeout_succeeds(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        Event::fake([ProjectDomainChanged::class]);
        $switched = false;
        Http::fake(function (HttpRequest $request) use (&$switched) {
            if ($request->method() === 'PUT') {
                $switched = true;

                return self::answeredTooSlowly($request);
            }
            $rows = self::switchDomains();
            if ($switched) {
                $rows[0]['type'] = 'addon';
                $rows[1]['type'] = 'main';
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            return Http::response(['data' => $rows]);
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->assertJsonPath('success', true);

        $this->assertSame('shop.example.com', $application->refresh()->domain);
        Event::assertDispatched(ProjectDomainChanged::class);
    }

    /** A switch the Engine's list does not show after the timeout keeps the timeout answer and changes no mirror. */
    public function test_set_as_primary_the_engine_does_not_show_keeps_the_timeout_answer(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        Event::fake([ProjectDomainChanged::class]);
        $this->fakeSlowDomainWrite('PUT', self::switchDomains());

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertStatus(503);

        $this->assertNotSame('shop.example.com', $application->refresh()->domain);
        Event::assertNotDispatched(ProjectDomainChanged::class);
    }

    /** A second switch while one runs is refused before any Engine call and fires nothing. */
    public function test_set_as_primary_refuses_a_concurrent_switch(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Event::fake([ProjectDomainChanged::class]);

        $writes = [];
        $this->fakeSwitchEngine(self::switchDomains(), $writes);

        $running = Cache::lock(EnginePrimaryDomainSwitch::lockKey($application->id), 120);
        $this->assertTrue($running->get());

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertStatus(409)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.domain.0', EnginePrimaryDomainSwitch::BUSY_REFUSAL);

        Http::assertNotSent(fn ($r): bool => str_contains($r->url(), "/projects/site1/domains"));
        $this->assertSame([], $writes);
        Event::assertNotDispatched(ProjectDomainChanged::class);
        $this->assertSame('site1.example.com', $application->refresh()->domain);

        $running->release();
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertOk();
        Event::assertDispatchedTimes(ProjectDomainChanged::class, 1);
    }

    /** An addon already on the site's root is only made main. */
    public function test_set_as_primary_sends_only_main_when_the_roots_match(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $writes = [];
        $this->fakeSwitchEngine(self::switchDomains('/main.example.com/public_html'), $writes);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertOk();

        $this->assertCount(1, $writes);
        $this->assertSame(['main' => true], $writes[0]->data());
    }

    /**
     * A container project's domains proxy to its app: no root is moved, and the
     * redeploy the Engine queued is followed in the background, not waited for.
     */
    public function test_set_as_primary_follows_a_container_redeploy(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        Queue::fake();

        $writes = [];
        $this->fakeSwitchEngine(
            [
                ['id' => 1, 'domain' => 'main.example.com', 'type' => 'main', 'details' => []],
                ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => []],
            ],
            $writes,
            // Engine: core/app/Http/Controllers/User/DomainController.php:410-413 -> redeploy_task (TaskResource)
            Http::response(['data' => ['domain' => 'shop.example.com', 'type' => 'main'], 'reload_pending' => false, 'redeploy_task' => ['id' => 77, 'status' => 'queued']]),
        );

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->assertJsonPath('success', true);

        $this->assertCount(1, $writes);
        $this->assertSame(['main' => true], $writes[0]->data());
        $this->assertSame('shop.example.com', $application->refresh()->domain);
        Queue::assertPushed(WatchDeployJob::class, fn (WatchDeployJob $job): bool => $job->applicationId === $application->id
            && $job->taskId === 77
            && $job->finishedType === 'user.instance.redeploy_finished'
            && $job->failedType === 'user.instance.redeploy_failed');
    }

    /** @return array<string, array{string, string}> */
    public static function engineSwitchRefusals(): array
    {
        return [
            'not an addon' => ['main_domain_switch_not_addon', 'Invalid domain type.'],
            'classic project on an older Engine' => ['main_domain_switch_container_only', EnginePrimaryDomainSwitch::CONTAINER_ONLY_REFUSAL],
            'the server\'s own name' => ['host_domain_not_allowed', EnginePrimaryDomainSwitch::HOST_DOMAIN_REFUSAL],
        ];
    }

    #[DataProvider('engineSwitchRefusals')]
    public function test_set_as_primary_answers_an_engine_refusal(string $code, string $message): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();

        $writes = [];
        // Engine: core/app/Lib/Domains/DomainAddressChange.php:52 -> ProblemException::one('main', ...)
        $this->fakeSwitchEngine(self::switchDomains(), $writes, Http::response([
            'message' => 'Engine refusal text.',
            'errors' => ['main' => ['Engine refusal text.']],
            'problems' => [['field' => 'main', 'code' => $code, 'message' => 'Engine refusal text.']],
        ], 422));

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.domain.0', $message);

        $this->assertSame('site1.example.com', $application->refresh()->domain);
        Http::assertNotSent(fn ($r): bool => str_contains($r->url(), '/wp/search-replace'));
    }

    /** A refusal the panel has no text for keeps the Engine's 422 and changes nothing. */
    public function test_set_as_primary_passes_an_unknown_engine_refusal_through(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $writes = [];
        // Engine: core/app/Http/Requests/DomainUpdateRequest.php:27 -> document_root rules
        $this->fakeSwitchEngine(self::switchDomains(), $writes, Http::response([
            'message' => 'The document root field format is invalid.',
            'errors' => ['document_root' => ['The document root field format is invalid.']],
        ], 422));

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertStatus(422);

        $this->assertSame('site1.example.com', $application->refresh()->domain);
    }

    /** The switch fires `ProjectDomainChanged`, so a WordPress site's URLs follow the new main domain. */
    public function test_set_as_primary_runs_the_wordpress_search_replace(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();

        $writes = [];
        $this->fakeSwitchEngine(self::switchDomains(), $writes);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertOk();

        Http::assertSent(fn ($r): bool => $r->method() === 'POST'
            && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/projects/site1/wp/search-replace')
            && ($r['search'] ?? null) === 'main.example.com'
            && ($r['replacement'] ?? null) === 'shop.example.com');
    }

    /**
     * The Engine refuses the search-replace while a task runs on the project,
     * so the switch is refused first instead of leaving the links on the old domain.
     */
    public function test_set_as_primary_of_a_wordpress_site_is_refused_while_the_engine_is_busy(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS])->save();
        Event::fake([ProjectDomainChanged::class]);

        $writes = [];
        $this->fakeSwitchEngine(self::switchDomains(), $writes, busy: ['site1']);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertStatus(409)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.domain.0', EngineText::SAFE_REFUSAL);

        $this->assertSame([], $writes);
        Event::assertNotDispatched(ProjectDomainChanged::class);
        $this->assertSame('site1.example.com', $application->refresh()->domain);
    }

    /**
     * A PanelAlpha Online name is served by the proxy only through a tunnel of
     * its own name, so one added as a plain addon is refused before any
     * Engine write.
     */
    public function test_set_as_primary_refuses_a_panelalpha_online_target_without_its_tunnel(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/TunnelController.php:60 -> TunnelController::index
            'engine.example.com/api/projects/site1/domains/site.panelalpha.online/tunnels' => Http::response(['data' => [
                ['id' => 7, 'hostname' => 'preview-1a2b.panelalpha.online', 'provider' => 'panelalpha', 'purpose' => 'preview', 'domain' => 'site.panelalpha.online'],
            ]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'main.example.com', 'type' => 'main', 'details' => [
                    'document_root' => '/main.example.com/public_html',
                ]],
                ['id' => 2, 'domain' => 'site.panelalpha.online', 'type' => 'addon', 'details' => [
                    'document_root' => '/site.panelalpha.online/public_html',
                ]],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/site.panelalpha.online/set-as-primary")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.domain.0', EnginePrimaryDomainSwitch::ONLINE_TARGET_REFUSAL);

        Http::assertNotSent(fn ($r): bool => in_array($r->method(), ['DELETE', 'POST', 'PUT'], true));
        $this->assertSame('site1.example.com', $application->refresh()->domain);
    }

    /**
     * The project's PanelAlpha Online address keeps its tunnel as an addon
     * after another domain became the main one, so it can be made the main
     * domain again.
     */
    public function test_set_as_primary_makes_the_panelalpha_online_address_main_again(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Queue::fake();
        Event::fake([ProjectDomainChanged::class]);

        $writes = [];
        $this->fakeSwitchEngine([
            ['id' => 1, 'domain' => 'shop.example.com', 'type' => 'main', 'details' => [
                'document_root' => '/site.panelalpha.online/public_html',
            ]],
            ['id' => 2, 'domain' => 'site.panelalpha.online', 'type' => 'addon', 'details' => [
                'document_root' => '/site.panelalpha.online/public_html',
            ]],
        ], $writes, tunnels: [
            ['id' => 7, 'hostname' => 'site.panelalpha.online', 'provider' => 'panelalpha', 'purpose' => 'default', 'domain' => 'site.panelalpha.online'],
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/site.panelalpha.online/set-as-primary")
            ->assertOk();

        $this->assertCount(1, $writes);
        $this->assertStringEndsWith('/projects/site1/domains/site.panelalpha.online', (string) parse_url($writes[0]->url(), PHP_URL_PATH));
        $this->assertSame(['main' => true], $writes[0]->data());
        $this->assertSame('site.panelalpha.online', $application->refresh()->domain);
        Event::assertDispatched(ProjectDomainChanged::class, fn (ProjectDomainChanged $e): bool => $e->oldDomain === 'shop.example.com'
            && $e->newDomain === 'site.panelalpha.online');
    }

    public function test_set_as_primary_rejects_a_non_addon_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'main.example.com', 'type' => 'main', 'details' => []],
            ['id' => 2, 'domain' => 'sub.example.com', 'type' => 'sub', 'details' => []],
        ]])]);

        // Old message `invalid_domain_type` (messages.php:134).
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/sub.example.com/set-as-primary")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.0.0', 'Invalid domain type.');

        Http::assertNotSent(fn ($r) => $r->method() === 'PUT');
    }

    public function test_set_as_primary_answers_the_old_panel_messages(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'main.example.com', 'type' => 'main', 'details' => []],
            ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => []],
        ]])]);

        // Unknown domain: the old controller answered `invalid_domain`
        // (ServerAccount/DomainController::setAsPrimaryDomain:379-381).
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/unknown.example.com/set-as-primary")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonValidationErrors(['domain'])
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.domain.0', 'Invalid domain');

        // The main domain itself: `cannot_set_primary_domain_already_primary`.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/main.example.com/set-as-primary")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.0.0', 'The selected domain is already the primary domain.');

        // A classic project whose domains carry no document root: `invalid_domain_document_root`.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.0.0', 'Invalid document root directory.');

        Http::assertNotSent(fn ($r) => $r->method() === 'PUT');
    }

    public function test_set_as_primary_requires_a_main_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // No main domain on the account: old `main_domain_not_found`
        // (AbstractDomains::findMainDomain).
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => ['document_root' => '/shop.example.com/public_html']],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:90
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com/set-as-primary")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.0.0', 'Main Domain not found on the hosting account.');

        Http::assertNotSent(fn ($r) => $r->method() === 'PUT');
    }

    public function test_domains_require_authentication(): void
    {
// CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
        $this->getJson('/api/server-accounts/1/domains')->assertUnauthorized();
    }

    public function test_installed_ssl_of_a_domain_with_ssl_turned_off_is_none_not_the_fallback_certificate(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Port 443 answers a domain added with `no_ssl` with the host's own
        // fallback certificate (self-signed, another name); the Engine keeps no
        // certificate for it (installed-ssl-cert 404).
        $fallback = $this->engineSslCheck('nossl.example.com', [
            'status' => 'domain_mismatch', 'issuer' => 'O', 'self_signed' => true, 'chain_trusted' => false,
            'covers_domain' => false, 'common_name' => TestNetwork::public(10), 'names' => [TestNetwork::public(10)],
        ]);
        $fallback['engine']['serves_installed'] = null;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            'engine.example.com/api/projects/site1/domains/nossl.example.com/ssl-check' => Http::response(['data' => $fallback]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:106 -> installed-ssl-cert
            'engine.example.com/api/projects/site1/domains/nossl.example.com/installed-ssl-cert' => Http::response(['message' => 'Not Found'], 404),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            // Engine: core/app/Http/Resources/DomainResource.php:32 -> details.ssl_disabled
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
                ['id' => 2, 'domain' => 'nossl.example.com', 'type' => 'addon', 'details' => ['ssl_disabled' => true, 'https_ports' => []]],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=nossl.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65 (no certificate)
            ->assertExactJson(['data' => null]);

        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/ssl-check'));
    }

    public function test_installed_ssl_reads_what_the_webserver_serves_and_shares_one_cached_check(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The installed file says trusted, but the webserver still serves the
        // expired certificate it loaded before (a renewal it never reloaded):
        // the server certificate is judged by the handshake, not the file.
        $served = $this->engineSslCheck('site1.example.com');
        $served['engine'] = [
            'address' => TestNetwork::private(5), 'answered' => true, 'refused' => false, 'error' => null,
            'certificate' => array_replace($served['public']['certificate'], [
                'status' => 'expired', 'expires_at' => '2026-10-01T00:00:00Z', 'days_remaining' => -15,
            ]),
            'serves_installed' => false,
        ];
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            'engine.example.com/api/projects/site1/domains/site1.example.com/ssl-check' => Http::response(['data' => $served]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/security-ssl.ts:37
            ->assertJsonPath('data.id', '')
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:548
            ->assertJsonPath('data.status', 'expired')
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:610
            ->assertJsonPath('data.valid', false)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/ssl-check.ts:63
            ->assertJsonPath('data.serves_installed', false)
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:204
            ->assertJsonPath('data.days_remaining', -15);

        // The detected certificate of the same domain is the public side of the
        // same check: one Engine ssl-check serves both reads.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->assertJsonPath('data.status', 'trusted');

        Http::assertSentCount(3);
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/ssl-check')));
    }

    /**
     * The Engine runs a few `ssl-check`s at once and answers one more 429
     * with `Retry-After` (a domain add or a certificate install holds the
     * slots): the read waits that long and asks again instead of a 502.
     */
    public function test_an_ssl_check_the_engine_is_too_busy_for_is_asked_again_after_retry_after(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
        Http::fakeSequence('engine.example.com/api/projects/site1/domains/site1.example.com/ssl-check')
            // Engine: core/app/Http/Middleware/LimitConcurrentRequests.php:34 -> 429 while the checks run
            ->push(['message' => '4 of these requests are already running. Try again in a moment.'], 429, ['Retry-After' => '3'])
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            ->push(['data' => $this->engineSslCheck('site1.example.com')]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:548
            ->assertJsonPath('data.status', 'trusted');

        Sleep::assertSequence([Sleep::for(3)->seconds()]);
        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/ssl-check')));
    }

    /**
     * An Engine still busy after the wait: the read shows the installed
     * certificate, and the next read asks for the check again.
     */
    public function test_an_ssl_check_the_engine_stays_too_busy_for_shows_the_installed_certificate(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Middleware/LimitConcurrentRequests.php:34 -> 429 while the checks run
            'engine.example.com/api/projects/site1/domains/site1.example.com/ssl-check' => Http::response(['message' => '4 of these requests are already running. Try again in a moment.'], 429, ['Retry-After' => '60']),
            // Engine: core/app/Http/Controllers/User/DomainController.php:107 -> installed-ssl-cert
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => $this->engineSslCertificate()]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
        ]);

        foreach ([1, 2] as $_) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
                ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=site1.example.com")
                ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/security-ssl.ts:17
                ->assertJsonPath('data.issuer_name', "Let's Encrypt");
        }

        // The wait is capped at 5 seconds, once per read; a busy answer is not kept.
        Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(5)->seconds()]);
        $this->assertCount(4, Http::recorded(fn ($request) => str_ends_with($request->url(), '/ssl-check')));
    }

    public function test_ssl_settings_are_judged_by_the_served_certificate_and_install_forgets_the_check(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $selfSigned = $this->engineSslCheck('site1.example.com');
        $selfSigned['engine']['certificate'] = array_replace($selfSigned['engine']['certificate'], ['status' => 'self_signed', 'self_signed' => true]);
        // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
        Http::fakeSequence('engine.example.com/api/projects/site1/domains/site1.example.com/ssl-check')
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            ->push(['data' => $selfSigned])
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            ->push(['data' => $this->engineSslCheck('site1.example.com')]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:107 -> installed-ssl-cert
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => $this->engineSslCertificate()]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:544 -> install-ssl-cert
            'engine.example.com/api/projects/site1/domains/site1.example.com/install-ssl-cert' => Http::response(['data' => ['domain' => 'site1.example.com']]),
        ]);

        // The file is a trusted certificate, the webserver serves a
        // self-signed one: the settings show what is served, the PEM is the file's.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:19
            ->getJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:13
            ->assertJsonPath('data.certificate.status', 'self_signed')
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:13
            ->assertJsonPath('data.certificate.self_signed', true)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/SitePasswordCard.vue:128
            ->assertJsonPath('data.certificate.valid', false)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:13
            ->assertJsonPath('data.certificate.issuer_name', trans('client-area::general.self_signed'))
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:13
            ->assertJsonPath('data.certificate.certificate_text', 'CERT-TEXT');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => 'site1.example.com',
                'certificate_id' => null,
                'certificate' => 'CERT',
                'key' => 'KEY',
                'cabundle' => 'CA',
            ])
            ->assertOk();

        // The install forgot the cached check, so the next read asks again.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:19
            ->getJson("/api/server-accounts/{$application->id}/ssl/settings/site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/security.api.ts:13
            ->assertJsonPath('data.certificate.status', 'trusted')
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/security/SitePasswordCard.vue:128
            ->assertJsonPath('data.certificate.valid', true);
    }

    public function test_detected_ssl_reads_what_the_applications_domain_serves(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            'engine.example.com/api/projects/site1/domains/site1.example.com/ssl-check' => Http::response(['data' => $this->engineSslCheck('site1.example.com', [], [
                'engine' => ['address' => TestNetwork::public(10), 'answered' => true, 'refused' => false, 'error' => null, 'certificate' => null, 'serves_installed' => false],
            ])]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:116
            ->assertJsonPath('data.issuer_name', "Let's Encrypt")
// CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:114
            ->assertJsonPath('data.self_signed', false)
// CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:115
            ->assertJsonPath('data.name_match', true)
            // The old probe's unix dates, from the Engine's ISO ones.
            ->assertJsonPath('data.not_before', 1788220800)
            ->assertJsonPath('data.not_after', 1795996800)
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-order-status.ts:58 (isValidDetectedSslCert)
            ->assertJsonPath('data.status', 'trusted')
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.points_here', true)
            ->assertJsonPath('data.serves_installed', false)
            ->assertJsonPath('data.checked_at', '2026-10-16T12:00:00Z');
    }

    /**
     * A panelalpha.online name is served to visitors by PanelAlpha's proxy with
     * a trusted certificate, while the project's own IP only has the one the
     * Engine signs itself (Engine: core/app/Lib/Domains/DomainPlan.php:19-23).
     */
    public function test_a_panelalpha_online_domain_is_judged_where_visitors_reach_it(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // The Engine's ssl-check dials the address DNS gives (the proxy) and matches
        // the wildcard, so the detected certificate is trusted and the server
        // certificate stays self-signed.
        $check = $this->engineSslCheck('site1-ab12.panelalpha.online', [
            'names' => ['*.panelalpha.online', 'panelalpha.online'],
            'common_name' => 'panelalpha.online',
        ], [
            'dns' => ['addresses' => [TestNetwork::public2(7)], 'expected' => [TestNetwork::public(10)], 'points_here' => false],
        ]);
        $check['public']['address'] = TestNetwork::public2(7);
        $check['engine']['certificate'] = array_replace($check['engine']['certificate'], [
            'status' => 'self_signed', 'self_signed' => true, 'issuer' => 'PanelAlpha',
        ]);
        // The DNS gives the proxy, not the project's IP, so the Engine says
        // `points_here: false`; the domain's own PanelAlpha Online tunnel shows
        // that visitors still reach this host.
        $this->fakeDomainWithTunnels('site1-ab12.panelalpha.online', $check, [
            $this->engineTunnel('site1-ab12.panelalpha.online', 'site1-ab12.panelalpha.online'),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=site1-ab12.panelalpha.online")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:114
            ->assertJsonPath('data.self_signed', false)
// CA reads: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->assertJsonPath('data.status', 'trusted')
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-order-status.ts:67
            ->assertJsonPath('data.points_here', true);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=site1-ab12.panelalpha.online")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:548
            ->assertJsonPath('data.status', 'self_signed');

        // One ssl-check and one tunnels read serve both certificate reads.
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/ssl-check')));
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/tunnels')));
    }

    /** A domain whose DNS points to another server and has no tunnel keeps `points_here: false` ("Wrong DNS"). */
    public function test_a_domain_pointing_elsewhere_without_a_tunnel_keeps_points_here_false(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeDomainWithTunnels('site1.example.com', $this->sslCheckPointingElsewhere('site1.example.com'), []);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-order-status.ts:67
            ->assertJsonPath('data.points_here', false);
    }

    /** A preview tunnel has its own name: it does not hide a real domain that points elsewhere. */
    public function test_a_preview_tunnel_does_not_hide_a_domain_pointing_elsewhere(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeDomainWithTunnels('site1.example.com', $this->sslCheckPointingElsewhere('site1.example.com'), [
            $this->engineTunnel('preview-ab12.panelalpha.online', 'site1.example.com', 'panelalpha', 'preview'),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-order-status.ts:67
            ->assertJsonPath('data.points_here', false);
    }

    public function test_a_cloudflare_tunnel_of_the_domain_counts_as_pointing_here(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeDomainWithTunnels('site1.example.com', $this->sslCheckPointingElsewhere('site1.example.com'), [
            $this->engineTunnel('Site1.Example.com', 'site1.example.com', 'cloudflare'),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-order-status.ts:67
            ->assertJsonPath('data.points_here', true);
    }

    public function test_a_failed_tunnel_read_keeps_the_engine_verdict(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeDomainWithTunnels('site1.example.com', $this->sslCheckPointingElsewhere('site1.example.com'), null);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-order-status.ts:67
            ->assertJsonPath('data.points_here', false);
    }

    public function test_no_tunnel_read_when_the_dns_points_here(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeDomainWithTunnels('site1.example.com', $this->engineSslCheck('site1.example.com'), []);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ssl-order-status.ts:67
            ->assertJsonPath('data.points_here', true);

        $this->assertCount(0, Http::recorded(fn ($request) => str_ends_with($request->url(), '/tunnels')));
    }

    /**
     * An Engine ssl-check of a domain whose DNS gives another address than the
     * project's, which presents a trusted certificate there.
     *
     * @return array<string, mixed>
     */
    private function sslCheckPointingElsewhere(string $domain): array
    {
        $check = $this->engineSslCheck($domain, [], [
            'dns' => ['addresses' => [TestNetwork::public2(7)], 'expected' => [TestNetwork::public(10)], 'points_here' => false],
        ]);
        $check['public']['address'] = TestNetwork::public2(7);

        return $check;
    }

    /**
     * A tunnel in the Engine's `TunnelResource` shape.
     *
     * @return array<string, mixed>
     */
    private function engineTunnel(string $hostname, string $domain, string $provider = 'panelalpha', string $purpose = 'default'): array
    {
        return [
            'id' => 1,
            'hostname' => $hostname,
            'provider' => $provider,
            'purpose' => $purpose,
            'domain' => $domain,
            'url' => 'https://'.$hostname.'/',
            'valid_until' => null,
            'details' => [],
        ];
    }

    /**
     * The Engine answers for one main domain: its ssl-check, its tunnels
     * (null: the tunnels read fails with 500) and the domains list.
     *
     * @param  array<string, mixed>  $check
     * @param  list<array<string, mixed>>|null  $tunnels
     */
    private function fakeDomainWithTunnels(string $domain, array $check, ?array $tunnels): void
    {
        if ($tunnels === null) {
            // Engine: core/app/Http/Controllers/User/TunnelController.php:47 -> tunnels index (Engine 5xx)
            $tunnelsResponse = Http::response(['message' => 'boom'], 500);
        } else {
            // Engine: core/app/Http/Controllers/User/TunnelController.php:47 -> tunnels index
            $tunnelsResponse = Http::response(['data' => $tunnels]);
        }

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            "engine.example.com/api/projects/site1/domains/{$domain}/ssl-check" => Http::response(['data' => $check]),
            "engine.example.com/api/projects/site1/domains/{$domain}/tunnels" => $tunnelsResponse,
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => $domain, 'type' => 'main', 'details' => []],
            ]]),
        ]);
    }

    public function test_detected_ssl_rejects_a_domain_of_another_project(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=foreign.example.com")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/entities/project/ui/DnsSslIndicator.vue:340
            ->assertJsonValidationErrors('domain');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ssl-check'));
    }

    public function test_detected_by_url_reads_the_served_certificate_verdict_for_the_project_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // An expired certificate is not valid even though it is CA-signed and
        // covers the name – the Engine's verdict, not the panel's arithmetic.
        // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
        Http::fake(['engine.example.com/api/projects/site1/domains/site1.example.com/ssl-check' => Http::response(['data' => $this->engineSslCheck('site1.example.com', [
            'issuer' => 'Test CA',
            'status' => 'expired',
            'expires_at' => '2026-10-01T00:00:00Z',
            'days_remaining' => -15,
        ])])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:100
            ->getJson("/api/projects/{$application->id}/ssl/certificate/detected-by-url")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/security-ssl.ts:17
            ->assertJsonPath('data.issuer_name', 'Test CA')
            ->assertJsonPath('data.self_signed', false)
            ->assertJsonPath('data.name_match', true)
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.days_remaining', -15);
    }

    /**
     * The Engine refuses deleting the **main** domain (422
     * `domain`). The panel's own guard answers first for the domain the mirror calls
     * main; when the mirror is stale and the delete reaches the Engine, the
     * Engine's field-keyed 422 surfaces unchanged.
     */
    public function test_the_engine_main_domain_refusal_surfaces_as_a_field_error(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:378 -> destroy (422 domain)
        Http::fake(['engine.example.com/api/projects/site1/domains/addon.example.com' => Http::response([
            'message' => 'Cannot delete the main domain: rename it with project_update instead.',
            'errors' => ['domain' => ['Cannot delete the main domain: rename it with project_update instead.']],
            'problems' => [['field' => 'domain', 'code' => 'domain', 'message' => 'Cannot delete the main domain: rename it with project_update instead.']],
        ], 422)]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/addon.example.com")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonValidationErrors('domain');
    }

    /**
     * The Engine's 422 keys name a field (here `cert`) instead of
     * key `0`; EngineValidationException maps the field through unchanged.
     */
    public function test_an_install_ssl_cert_422_keyed_cert_surfaces(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:515 -> install-ssl-cert (422 cert)
        Http::fake(['engine.example.com/api/projects/site1/domains/site1.example.com/install-ssl-cert' => Http::response([
            'message' => 'The certificate is not valid.',
            'errors' => ['cert' => ['The certificate is not valid.']],
            'problems' => [['field' => 'cert', 'code' => 'cert_invalid', 'message' => 'The certificate is not valid.']],
        ], 422)]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => 'site1.example.com',
                'certificate_id' => null,
                'certificate' => 'CERT',
                'key' => 'KEY',
                'cabundle' => 'CA',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:406
            // The Engine's `cert` is answered under the field the dialog sent.
            ->assertJsonValidationErrors('certificate')
            ->assertJsonMissingValidationErrors('cert');
    }

    public function test_removing_a_certificate_puts_the_domain_back_on_the_server_certificate(): void
    {
        Event::fake([SslCertificateInstalled::class]);
        $user = User::factory()->create();
        $application = $this->application($user);

        $trusted = $this->engineSslCheck('site1.example.com');
        $serverCert = $this->engineSslCertificate('site1.example.com', [
            'issuer_name' => 'PanelAlpha',
            'issuer_common_name' => 'PanelAlpha',
            'self_signed' => true,
            'status' => 'self_signed',
            'chain_trusted' => false,
        ]);
        $selfSignedCheck = $this->engineSslCheck('site1.example.com', [
            'status' => 'self_signed',
            'issuer' => 'PanelAlpha',
            'self_signed' => true,
            'chain_trusted' => false,
            'signer' => ['common_name' => 'PanelAlpha', 'organization' => 'PanelAlpha', 'country' => 'US'],
        ]);

        // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check, once before and once after the removal
        Http::fakeSequence('engine.example.com/api/projects/site1/domains/site1.example.com/ssl-check')
            ->push(['data' => $trusted])
            ->push(['data' => $selfSignedCheck]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:626 -> destroyInstalledSslCert
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['data' => $serverCert]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65 (the installed-certificate read)
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/security-ssl.ts:17 (`status`, `self_signed`, `issuer_name`)
            ->assertJsonPath('data.status', 'trusted');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:147 (the dialog's actions; the v1 SPA adds Remove below them)
            ->deleteJson("/api/server-accounts/{$application->id}/ssl/certificates/installed?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/ssl-status.ts:8 (`self_signed`, `name_match`, `issuer_name`)
            ->assertJsonPath('data.issuer_name', 'PanelAlpha')
            ->assertJsonPath('data.self_signed', true)
            ->assertJsonPath('data.status', 'self_signed')
            ->assertJsonPath('data.valid', false);

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/domains/site1.example.com/installed-ssl-cert'));

        Event::assertDispatched(SslCertificateInstalled::class, fn (SslCertificateInstalled $event): bool => $event->application['id'] === $application->id
            && $event->channel === 'user.'.$user->gravatarHash());

        // The removal drops the cached ssl-check: the next read asks again and
        // shows the certificate the domain carries now.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65 (the installed-certificate read)
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=site1.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/ssl/ui/ssl-status.ts:8 (`self_signed`, `name_match`, `issuer_name`)
            ->assertJsonPath('data.issuer_name', 'PanelAlpha')
            ->assertJsonPath('data.self_signed', true)
            ->assertJsonPath('data.status', 'self_signed');
    }

    /**
     * @return array<string, array{int}>
     */
    public static function engineWithoutTheRemovalRoute(): array
    {
        return [
            'an Engine whose path serves only the GET (405)' => [405],
            'an Engine without the path at all (404)' => [404],
        ];
    }

    #[DataProvider('engineWithoutTheRemovalRoute')]
    public function test_an_engine_without_the_removal_route_is_refused_in_plain_words(int $status): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:626 -> destroyInstalledSslCert
            'engine.example.com/api/projects/site1/domains/site1.example.com/installed-ssl-cert' => Http::response(['message' => 'Method Not Allowed'], $status),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:147 (the dialog's actions; the v1 SPA adds Remove below them)
            ->deleteJson("/api/server-accounts/{$application->id}/ssl/certificates/installed?domain=site1.example.com")
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:406 (`getErrorMessage` of the refusal)
            ->assertJsonPath('message', SslCertificateService::SSL_REMOVE_UNAVAILABLE)
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:406 (`getErrorMessage` of the refusal)
            ->assertJsonPath('errors.domain.0', SslCertificateService::SSL_REMOVE_UNAVAILABLE);
    }

    public function test_removing_a_certificate_of_a_domain_that_is_not_the_projects_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ]]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:147 (the dialog's actions; the v1 SPA adds Remove below them)
            ->deleteJson("/api/server-accounts/{$application->id}/ssl/certificates/installed?domain=other.example.com")
            ->assertStatus(422);

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    /**
     * The Engine takes an empty map as "remove every directive", so a body cut off
     * in transit or a JSON object is refused. Only a list is rows; an empty list still clears them.
     */
    public function test_php_settings_that_are_not_a_list_of_rows_are_refused_and_nothing_is_sent(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list; core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response(null, 204),
        ]);
        $url = "/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings";

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '[{"directive":"memory_limit","value":"400M"')
            ->assertStatus(400);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->putJson($url, ['directive' => 'memory_limit', 'value' => '400M'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsModal.vue:381 (errors group loop)
            ->assertJsonValidationErrors('settings');

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->putJson($url, [])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/site1.example.com/php-directives')
            && $request['settings'] === []);
    }

    /**
     * An `aliases` object would replace the domain's alias list (dropping the `www.` alias).
     */
    public function test_aliases_sent_as_an_object_are_refused_before_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/*' => Http::response(['data' => [
            ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => ['aliases' => ['www.shop.example.com']]],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", ['aliases' => ['a' => 'b.example.com']])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152 (errors group loop)
            ->assertJsonValidationErrors('aliases');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'blog.example.com', 'type' => 'addon', 'aliases' => ['a' => 'www.blog.example.com']])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388 (errors group loop)
            ->assertJsonValidationErrors('aliases');

        Http::assertNotSent(fn ($request) => in_array($request->method(), ['PUT', 'POST'], true));
    }

    /**
     * A domain with SSL turned off has no HTTPS site; port 443 answers with the
     * host's fallback certificate (another site's), which is not this domain's.
     */
    public function test_the_detected_certificate_of_a_domain_with_ssl_turned_off_is_none(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list (`details.ssl_disabled`)
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 2, 'domain' => 'nossl.example.com', 'type' => 'addon', 'details' => ['ssl_disabled' => true]],
        ]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=nossl.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11 (no certificate)
            ->assertExactJson(['data' => null]);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/ssl'));
    }

    /**
     * An install under `shop.example.com.` forgets the check the pages read under the plain name.
     */
    public function test_the_ssl_check_of_a_name_with_a_trailing_dot_is_the_plain_names(): void
    {
        $application = $this->application(User::factory()->create());
        $key = new \ReflectionMethod(SslCertificateService::class, 'sslCheckKey');

        $this->assertSame($key->invoke(null, $application, 'shop.example.com'), $key->invoke(null, $application, 'Shop.Example.com.'));
    }

    /**
     * The certificate is the plain name's, so the installed read and the delete find it.
     */
    public function test_an_ssl_install_under_a_trailing_dot_installs_for_the_plain_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:515 -> install-ssl-cert
        Http::fake([
            'engine.example.com/api/projects/site1/domains/site1.example.com/install-ssl-cert' => Http::response(['data' => ['domain' => 'site1.example.com']]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => 'site1.example.com.',
                'certificate_id' => null,
                'certificate' => 'CERT',
                'key' => 'KEY',
                'cabundle' => 'CA',
            ])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/site1.example.com/install-ssl-cert'));
    }

    /**
     * The Engine stores the version, then rebuilds the domain's PHP handler in the
     * same call, which on a busy host outlives the panel's 30 s. A version the
     * Engine already shows is a success.
     */
    public function test_a_php_version_the_engine_shows_after_a_slow_answer_is_set(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $shown = '8.3';
        Http::fake(function (HttpRequest $request) use (&$shown) {
            if ($request->method() === 'PUT') {
                return self::answeredTooSlowly($request);
            }
            if (str_ends_with($request->url(), '/php-version')) {
                // Engine: core/app/Http/Controllers/DomainController.php:48 -> php-version
                return Http::response(['data' => $shown]);
            }
            if (str_ends_with($request->url(), '/available-versions')) {
                // Engine: core/app/Http/Controllers/PhpController.php:22 -> available-versions
                return Http::response(['data' => ['8.2', '8.3']]);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            return Http::response(['data' => [['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []]]]);
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-version", ['php_version' => '8.3'])
            ->assertOk();

        // A version the Engine does not show keeps the timeout answer.
        $shown = '8.2';
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com/php-version", ['php_version' => '8.3'])
            ->assertStatus(503);
    }

    /**
     * The Engine took a domain write and did not answer within the call
     * timeout (cURL 28 after connecting), as a busy Engine does while it
     * rebuilds other projects' webserver configuration.
     */
    private static function answeredTooSlowly(HttpRequest $request): RejectedPromise
    {
        return new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Psr7Request($request->method(), $request->url()), null, ['errno' => 28, 'connect_time' => 0.002, 'primary_ip' => TestNetwork::PRIVATE_10]));
    }

    /**
     * Fakes once per test: `Http::fake` adds a closure to the ones already set
     * and the first one keeps answering, so a test whose Engine list changes
     * passes a closure that reads the rows at request time.
     *
     * @param  list<array<string, mixed>>|Closure(): list<array<string, mixed>>  $rows
     */
    private function fakeSlowDomainWrite(string $method, array|Closure $rows): void
    {
        Http::fake(function (HttpRequest $request) use ($method, $rows) {
            if ($request->method() === $method) {
                return self::answeredTooSlowly($request);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            return Http::response(['data' => $rows instanceof Closure ? $rows() : $rows]);
        });
    }

    /**
     * The Engine lists a new domain's row before it writes the
     * vhost, and drops the row when that fails, so a listed domain after the
     * timeout is still being added: 202 `pending`, not `success` alone, and
     * no "domain created" event yet.
     */
    public function test_a_domain_create_the_engine_lists_after_the_timeout_is_still_under_way(): void
    {
        Event::fake([ProjectDomainCreated::class]);
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSlowDomainWrite('POST', [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => ['aliases' => ['www.shop.example.com']]],
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'Shop.example.com', 'type' => 'addon'])
            ->assertStatus(202)
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:58 (any 2xx: the list is read again)
            ->assertJson(['success' => true, 'pending' => true, 'message' => ServerAccountService::DOMAIN_CREATE_PENDING]);
        Event::assertNotDispatched(ProjectDomainCreated::class);
    }

    public function test_a_domain_create_the_engine_does_not_show_yet_keeps_the_timeout_answer(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSlowDomainWrite('POST', [['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []]]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'shop.example.com', 'type' => 'addon'])
            ->assertStatus(503);

        // The Engine's base domains, the list read before the write (whether the name is below one of the project's
        // own domains), the write and the lookups after it.
        Http::assertSentCount(3 + ServerAccountService::ACCOUNT_LOOKUPS);
        Sleep::assertSleptTimes(ServerAccountService::ACCOUNT_LOOKUPS - 1);
    }

    public function test_a_domain_delete_the_engine_finished_after_the_timeout_succeeds(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSlowDomainWrite('DELETE', [['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []]]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/shop.example.com")
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->assertJson(['success' => true]);
    }

    /**
     * A delete the Engine still lists after the timeout is under way: 202 `pending`,
     * and the DNS and e-mail hooks wait for a confirmed delete.
     */
    public function test_a_domain_delete_the_engine_still_lists_after_the_timeout_is_under_way(): void
    {
        Event::fake([ProjectDomainDeleted::class]);
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeSlowDomainWrite('DELETE', [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
            ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => []],
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/shop.example.com")
            ->assertStatus(202)
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:58
            ->assertJson(['success' => true, 'pending' => true, 'message' => ServerAccountService::DOMAIN_DELETE_PENDING]);
        Event::assertNotDispatched(ProjectDomainDeleted::class);
        Http::assertSentCount(1 + ServerAccountService::ACCOUNT_LOOKUPS);
    }

    public function test_a_domain_update_succeeds_only_when_the_engine_shows_the_sent_values(): void
    {
        Sleep::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $row = static fn (string $root): array => ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => ['document_root' => $root]];
        $listedRoot = '/shop.example.com/public_html';
        $this->fakeSlowDomainWrite('PUT', static function () use ($row, &$listedRoot): array {
            return [$row($listedRoot)];
        });

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", ['document_root' => '/shop.example.com/public_html'])
            ->assertOk();

        // Still the old value: the outcome is unknown, so the timeout stands.
        $listedRoot = '/shop.example.com/old';
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", ['document_root' => '/shop.example.com/public_html'])
            ->assertStatus(503);
    }

    /**
     * A 226-229 character addon domain leaves no room for its `www.` alias, so the
     * domain itself is refused; 225 still works.
     */
    public function test_an_addon_domain_too_long_for_its_www_alias_is_refused_on_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $name = static fn (int $last): string => str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', $last).'.com';
        $this->assertSame(226, strlen($name(30)));

        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => $name(30), 'type' => 'addon'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388 (the field error of the form's domain input)
            ->assertJsonValidationErrors(['domain'])
            ->assertJsonMissingValidationErrors(['aliases']);
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');

        // The longest one that fits still goes through, with its alias.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => $name(29), 'type' => 'addon'])
            ->assertOk();
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && $request['domain'] === $name(29)
            && $request['aliases'] === ['www.'.$name(29)]);
    }

    public function test_repeated_aliases_are_sent_once(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'shop.example.com', 'type' => 'addon', 'aliases' => ['x.example.com', 'X.example.com', 'www.shop.example.com']])
            ->assertOk();

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/projects/site1/domains')
            && $request['aliases'] === ['x.example.com', 'www.shop.example.com']);
    }

    /**
     * A certificate uploaded while the project is still being created is refused
     * (422 keyed `domain`): the create would write the project's own certificate over it.
     */
    public function test_a_certificate_upload_while_the_project_is_pending_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $application->forceFill(['status' => 'pending'])->save();

        // Engine: core/app/Http/Controllers/User/DomainController.php:515 -> install-ssl-cert
        Http::fake(['engine.example.com/api/projects/site1/domains/site1.example.com/install-ssl-cert' => Http::response(['data' => []])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:139
            ->putJson("/api/server-accounts/{$application->id}/ssl/certificates/install", [
                'domain' => 'site1.example.com',
                'certificate_id' => null,
                'certificate' => 'CERT',
                'key' => 'KEY',
                'cabundle' => '',
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:406
            ->assertJsonPath('errors.domain.0', \PanelAlpha\ClientArea\Provisioning\ProvisionWaiter::STILL_CREATING);

        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/install-ssl-cert'));
    }

    /**
     * Taking the shared base domain would make every other client's free name below
     * it unavailable. The base, a name above it and an alias of it are refused.
     */
    public function test_the_engines_shared_base_domain_is_refused_as_a_project_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/SystemController.php:71 -> info (:171 `sites_base_domain`)
            'engine.example.com/api/system/info' => Http::response(['data' => ['sites_base_domain' => '192-0-2-25.nip.io']]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
                ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => ['aliases' => ['www.shop.example.com']]],
            ]]),
        ]);

        foreach ([
            '192-0-2-25.nip.io' => sprintf(DomainValidation::PLATFORM_BASE, '192-0-2-25.nip.io'),
            'WWW.192-0-2-25.nip.io' => sprintf(DomainValidation::PLATFORM_BASE, '192-0-2-25.nip.io'),
            'nip.io' => sprintf(DomainValidation::ABOVE_PLATFORM_BASE, 'nip.io', '192-0-2-25.nip.io'),
        ] as $domain => $message) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
                ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => $domain, 'type' => 'addon'])
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388 (the field error of the form's domain input)
                ->assertJsonPath('errors.domain.0', $message);
        }

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/shop.example.com", ['aliases' => ['www.shop.example.com', '192-0-2-25.nip.io']])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:285 (no field for `aliases`: the dialog's alert shows it)
            ->assertJsonPath('errors.aliases.0', sprintf(DomainValidation::PLATFORM_BASE, '192-0-2-25.nip.io'));

        Http::assertNotSent(fn (HttpRequest $request): bool => in_array($request->method(), ['PUT', 'POST'], true));
        // One read of the Engine's bases serves every name.
        $this->assertCount(1, Http::recorded(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/system/info')));
    }

    /**
     * The Engine stores a document root for such a domain but never serves it. The
     * unchanged root the edit dialog sends back with a redirect change passes.
     */
    public function test_a_domain_proxied_to_the_app_offers_no_document_root_and_refuses_a_new_one(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $rows = [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['document_root' => '/public_html']],
            ['id' => 2, 'domain' => 'app.example.com', 'type' => 'addon', 'details' => ['document_root' => '/public_html/app', 'aliases' => ['www.app.example.com']]],
        ];
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ProxyRuleController.php:50 -> index
            'engine.example.com/api/proxy-rules' => Http::response(['data' => [
                ['id' => 7, 'username' => 'site1', 'enabled' => true, 'transport' => 'http', 'listen_port' => 80, 'server_name' => 'www.app.example.com', 'upstream_host' => TestNetwork::LOOPBACK, 'upstream_port' => 3000],
                ['id' => 8, 'username' => 'site1', 'enabled' => false, 'transport' => 'http', 'listen_port' => 443, 'server_name' => 'site1.example.com', 'upstream_host' => TestNetwork::LOOPBACK, 'upstream_port' => 3000],
                ['id' => 9, 'username' => 'site1', 'enabled' => true, 'transport' => 'http', 'listen_port' => 8080, 'server_name' => 'site1.example.com', 'upstream_host' => TestNetwork::LOOPBACK, 'upstream_port' => 3000],
            ]]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list; :320 -> update
            'engine.example.com/api/projects/site1/domains*' => fn (HttpRequest $request) => $request->method() === 'PUT'
                ? Http::response(['success' => true])
                // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
                : Http::response(['data' => $rows]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/domains")
            ->assertOk()
// CA reads: src/views/hosting/domains/row-actions.ts:48 (the document root field)
            ->assertJsonPath('data.0.capabilities.can_update_document_root', true)
// CA reads: src/views/hosting/domains/row-actions.ts:48 (the document root field)
            ->assertJsonPath('data.1.capabilities.can_update_document_root', false)
// CA reads: src/views/hosting/domains/domains-actions.ts:43 (Edit stays for the redirect)
            ->assertJsonPath('data.1.capabilities.can_redirect', true);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/app.example.com", ['document_root' => '/public_html/other', 'redirect_enabled' => false])
            ->assertStatus(422)
// CA reads: src/views/hosting/domains/row-actions.ts:103 (the refusal under the field)
            ->assertJsonPath('errors.document_root.0', ProxiedDomains::DOCUMENT_ROOT_UNUSED);
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PUT');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/app.example.com", ['document_root' => '/public_html/app', 'redirect_enabled' => false])
            ->assertOk();
        // The main domain's rules are off or on another port: it keeps its document root.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", ['document_root' => '/public_html/site', 'redirect_enabled' => false])
            ->assertOk();
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/domains/site1.example.com')
            && $request['document_root'] === '/public_html/site');
    }
}
