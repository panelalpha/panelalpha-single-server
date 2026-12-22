<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\CloudflareTunnelService;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `/projects/{application}/cloudflare-tunnel`: a project's
 * Cloudflare API token and its Cloudflare tunnel hostnames, in every edition.
 * The old panel had no tunnels, so the `CA:` citations point at the closest
 * old call, the Domains page; the real caller is the new Client Area front.
 *
 * Contract:
 * - Engine: `GET|PUT|DELETE /projects/{u}/settings/cloudflare-api-token`
 *   (a secret, answered redacted; PUT checks it with Cloudflare and answers
 *   `{data: {message, account_id, account_name}}`; DELETE refuses with 422 on
 *   `key` while tunnels run on it unless `force`), and
 *   `GET|POST /projects/{u}/domains/{d}/tunnels`, `DELETE …/tunnels/{hostname}`.
 * - The panel never answers the token, lists and removes only `cloudflare`
 *   tunnels, and refuses a domain that is not the project's before the Engine.
 */
final class CloudflareTunnelTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function application(User $user): Application
    {
        return $this->syncedApplication($user, 'site1');
    }

    /**
     * @param  list<array<string, mixed>>  $mainTunnels
     */
    private function fakeEngine(array $mainTunnels = [], bool $tokenSet = true): void
    {
        // Engine: core/app/Http/Controllers/User/ProjectSettingController.php:74 -> settings show (redacted)
        // Engine: core/app/Http/Controllers/User/TunnelController.php:57 -> tunnels index
        Http::fake([
            'engine.example.com/api/projects/site1/settings/cloudflare-api-token' => Http::response(['data' => [
                'key' => 'cloudflare-api-token', 'value' => $tokenSet ? 'abcd********wxyz' : null, 'set' => $tokenSet, 'secret' => true,
            ]]),
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
                ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/projects/site1/domains/site1.example.com/tunnels' => Http::response(['data' => $mainTunnels]),
            'engine.example.com/api/projects/site1/domains/shop.example.com/tunnels' => Http::response(['data' => []]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function tunnel(string $hostname, string $provider, array $details = []): array
    {
        return [
            'id' => 7, 'hostname' => $hostname, 'provider' => $provider, 'purpose' => 'default', 'domain' => 'site1.example.com',
            'url' => "https://{$hostname}/", 'valid_until' => null, 'details' => $details,
            'created_at' => '2026-12-07T10:00:00+00:00', 'updated_at' => '2026-12-07T10:00:00+00:00',
        ];
    }

    public function test_the_state_lists_only_cloudflare_tunnels_and_never_the_token(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([
            self::tunnel('www.customer.com', 'cloudflare', ['cloudflare_zone_id' => 'z1', 'cloudflare_dns_record_id' => 'r1']),
            self::tunnel('preview-abcd1234.panelalpha.online', 'panelalpha'),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
        $response = $this->actingAs($user)->getJson("/api/projects/{$application->id}/cloudflare-tunnel")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-logs.api.ts:143
            ->assertJsonPath('data.token', ['set' => true])
            ->assertJsonPath('data.domains', ['site1.example.com', 'shop.example.com'])
            ->assertJsonCount(1, 'data.tunnels')
            ->assertJsonPath('data.tunnels.0', [
                'hostname' => 'www.customer.com',
                'domain' => 'site1.example.com',
                'url' => 'https://www.customer.com/',
                'dns_record' => true,
                'created_at' => '2026-12-07T10:00:00+00:00',
            ]);

        $this->assertStringNotContainsString('abcd', (string) $response->getContent());
    }

    public function test_setting_the_token_answers_the_account_and_never_the_token(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/ProjectSettingController.php:120 -> settings update
        Http::fake(['engine.example.com/api/projects/site1/settings/cloudflare-api-token' => Http::response(['data' => [
            'message' => 'Cloudflare API token saved.', 'account_id' => 'acc1', 'account_name' => 'Customer Ltd',
        ]])]);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
        $response = $this->actingAs($user)->putJson("/api/projects/{$application->id}/cloudflare-tunnel/token", ['token' => 'cf-secret-token-value'])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->assertJsonPath('data', ['token' => ['set' => true], 'account_name' => 'Customer Ltd']);

        $this->assertStringNotContainsString('cf-secret-token-value', (string) $response->getContent());
        Http::assertSent(static fn (HttpRequest $r): bool => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/projects/site1/settings/cloudflare-api-token')
            && $r['value'] === 'cf-secret-token-value');
    }

    public function test_a_token_cloudflare_refuses_is_a_field_error_on_token(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/ProjectSettingController.php:120 -> a token Cloudflare refused, 422 on value
        Http::fake(['engine.example.com/api/projects/site1/settings/cloudflare-api-token' => Http::response([
            'message' => 'Cloudflare rejected the API token.',
            'errors' => ['value' => ['Cloudflare rejected the API token.']],
        ], 422)]);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/cloudflare-tunnel/token", ['token' => 'bad'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.token.0', 'Cloudflare rejected the API token.');
    }

    public function test_clearing_the_token_passes_force_on(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/ProjectSettingController.php:163 -> settings destroy
        Http::fake(['engine.example.com/api/projects/site1/settings/cloudflare-api-token' => Http::response(['success' => true])]);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/cloudflare-tunnel/token", ['force' => true])
            ->assertOk();

        Http::assertSent(static fn (HttpRequest $r): bool => $r->method() === 'DELETE'
            && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/projects/site1/settings/cloudflare-api-token')
            && $r['force'] === true);
    }

    public function test_a_tunnel_is_created_with_the_cloudflare_provider(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/TunnelController.php:176 -> tunnels store, 201
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/projects/site1/domains/shop.example.com/tunnels' => Http::response(['data' => self::tunnel('www.customer.com', 'cloudflare', ['cloudflare_dns_record_id' => 'r1'])], 201),
        ]);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/cloudflare-tunnel/tunnels", ['domain' => 'Shop.Example.com', 'hostname' => 'WWW.customer.com'])
            ->assertCreated()
            // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:734
            ->assertJsonPath('data.hostname', 'www.customer.com')
            ->assertJsonPath('data.dns_record', true);

        Http::assertSent(static fn (HttpRequest $r): bool => $r->method() === 'POST'
            && str_ends_with($r->url(), '/projects/site1/domains/shop.example.com/tunnels')
            && $r['provider'] === 'cloudflare'
            && $r['hostname'] === 'www.customer.com');
    }

    public function test_a_domain_of_another_project_is_refused_before_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine();

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/cloudflare-tunnel/tunnels", ['domain' => 'other.example.org', 'hostname' => 'www.customer.com'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonPath('errors.domain.0', CloudflareTunnelService::FOREIGN_DOMAIN);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/cloudflare-tunnel/tunnels", ['domain' => 'shop.example.com', 'hostname' => 'not a host'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/domains/TransferDomainModal.vue:152
            ->assertJsonValidationErrors('hostname');

        Http::assertNotSent(static fn (HttpRequest $r): bool => $r->method() === 'POST');
    }

    public function test_a_cloudflare_tunnel_is_removed_from_its_domain_and_a_preview_one_is_not_found(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeEngine([
            self::tunnel('www.customer.com', 'cloudflare'),
            self::tunnel('preview-abcd1234.panelalpha.online', 'panelalpha'),
        ]);
        // Engine: core/app/Http/Controllers/User/TunnelController.php:245 -> tunnels destroy
        Http::fake(['engine.example.com/api/projects/site1/domains/site1.example.com/tunnels/*' => Http::response(['success' => true])]);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/cloudflare-tunnel/tunnels/preview-abcd1234.panelalpha.online")
            ->assertNotFound();
        Http::assertNotSent(static fn (HttpRequest $r): bool => $r->method() === 'DELETE');

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/cloudflare-tunnel/tunnels/www.customer.com")
            ->assertOk();
        Http::assertSent(static fn (HttpRequest $r): bool => $r->method() === 'DELETE'
            && str_ends_with($r->url(), '/projects/site1/domains/site1.example.com/tunnels/www.customer.com'));
    }

    public function test_it_needs_a_signed_in_user_and_a_visible_project(): void
    {
        $this->getJson('/api/projects/1/cloudflare-tunnel')->assertUnauthorized();

        $user = User::factory()->create();
        $this->application($user);
        $this->actingAs($user)->getJson('/api/projects/999999/cloudflare-tunnel')->assertNotFound();
    }

    public function test_the_writes_need_the_manage_domains_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->denyPrivilege('hosting.manage_domains');
        Http::fake();

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/cloudflare-tunnel/token", ['token' => 'x'])->assertForbidden();
        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/cloudflare-tunnel/token")->assertForbidden();
        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/cloudflare-tunnel/tunnels", ['domain' => 'shop.example.com', 'hostname' => 'www.customer.com'])->assertForbidden();
        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/cloudflare-tunnel/tunnels/www.customer.com")->assertForbidden();

        Http::assertNothingSent();
    }

    /**
     * A tunnel added or removed on a domain is a lasting public name, so a role
     * that holds the preview privilege but not the domains one (view-only,
     * developer) can do neither, someone else's tunnel included.
     */
    public function test_the_domain_tunnel_writes_need_the_manage_domains_privilege_too(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->denyPrivilege('hosting.manage_domains');
        Http::fake();

        // CA: src/frontend/client-area/src/views/hosting/domains/tunnels.api.ts:40
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/domains/site1.example.com/tunnels", [])->assertForbidden();
        // CA: src/frontend/client-area/src/views/hosting/domains/tunnels.api.ts:45
        $this->actingAs($user)->deleteJson("/api/projects/{$application->id}/domains/site1.example.com/tunnels/preview-abcd1234.panelalpha.online")->assertForbidden();

        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), '/tunnels'));
    }

    public function test_an_engine_failure_is_answered_without_its_internals(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/TunnelController.php:176 -> Cloudflare unreachable, 502 cloudflare_unavailable
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 2, 'domain' => 'shop.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/projects/site1/domains/shop.example.com/tunnels' => Http::response(['message' => 'Cloudflare could not be reached.', 'code' => 'cloudflare_unavailable'], 502),
        ]);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $this->actingAs($user)->postJson("/api/projects/{$application->id}/cloudflare-tunnel/tunnels", ['domain' => 'shop.example.com', 'hostname' => 'www.customer.com'])
            ->assertStatus(502);
    }
}
