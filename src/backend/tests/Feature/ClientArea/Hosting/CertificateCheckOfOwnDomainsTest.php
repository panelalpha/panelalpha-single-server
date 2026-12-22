<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The onboarding certificate check and the MCP tool `domain_certificate_check`
 * answer for every name the user's projects answer for: addon domains,
 * subdomains and aliases, not the main domain only. Another user's stay refused.
 */
final class CertificateCheckOfOwnDomainsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string ALIAS = 'promo.example.net';

    private function application(User $user): Application
    {
        $application = $this->syncedApplication($user, 'site1', ['domain_names' => [
            'site1.example.com', 'www.site1.example.com', 'shop.example.org', 'www.shop.example.org', self::ALIAS, 'blog.site1.example.com', 'plain.example.org',
        ]]);
        // Engine: core/app/Http/Controllers/User/DomainController.php:77 -> index
        // Engine: core/app/Http/Controllers/User/DomainController.php:171 -> sslCheck
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => ['aliases' => ['www.site1.example.com']]],
                ['id' => 2, 'domain' => 'shop.example.org', 'type' => 'addon', 'details' => ['aliases' => ['www.shop.example.org', self::ALIAS]]],
                ['id' => 3, 'domain' => 'blog.site1.example.com', 'type' => 'sub', 'details' => ['aliases' => []]],
                ['id' => 4, 'domain' => 'plain.example.org', 'type' => 'addon', 'details' => ['aliases' => [], 'ssl_disabled' => true]],
            ]]),
            'engine.example.com/api/projects/site1/domains/shop.example.org/ssl-check' => Http::response(['data' => $this->engineSslCheck('shop.example.org')]),
            'engine.example.com/api/projects/site1/domains/blog.site1.example.com/ssl-check' => Http::response(['data' => $this->engineSslCheck('blog.site1.example.com')]),
        ]);

        return $application;
    }

    #[DataProvider('ownNames')]
    public function test_the_check_answers_for_an_addon_domain_a_subdomain_and_an_alias(string $name, string $status): void
    {
        $user = User::factory()->create();
        $this->application($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:287 (GET instances/onboarding/ssl-certificate)
        $this->actingAs($user)
            ->getJson('/api/projects/onboarding/ssl-certificate?domain='.$name)
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:288
            ->assertJsonPath('is_ssl_certificate_detected', true)
            // The two keys an API client reads the verdict from; the Client Area reads the first only.
            ->assertJsonPath('ssl_certificate.status', $status)
            ->assertJsonPath('ssl_certificate.valid', $status === 'trusted');

        $result = $this->toolCall($user, 'domain_certificate_check', ['domain' => $name]);
        $this->assertNotTrue($result['isError'] ?? false, (string) json_encode($result));
        $this->assertStringContainsString($status, (string) json_encode($result));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ownNames(): array
    {
        return [
            'an addon domain' => ['shop.example.org', 'trusted'],
            'its www alias' => ['www.shop.example.org', 'trusted'],
            'a subdomain' => ['blog.site1.example.com', 'trusted'],
            // The certificate names the addon domain only, so a visitor of the alias is warned.
            'an alias the certificate does not name' => [self::ALIAS, 'domain_mismatch'],
        ];
    }

    public function test_a_domain_added_without_ssl_has_no_certificate(): void
    {
        $user = User::factory()->create();
        $this->application($user);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:287 (GET instances/onboarding/ssl-certificate)
        $this->actingAs($user)
            ->getJson('/api/projects/onboarding/ssl-certificate?domain=plain.example.org')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:288
            ->assertJsonPath('is_ssl_certificate_detected', false);
    }

    public function test_a_name_of_no_project_is_refused_before_the_engine(): void
    {
        $user = User::factory()->create();
        $this->application($user);

        foreach (['victim.example.net', 'sub.shop.example.org'] as $name) {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:287 (GET instances/onboarding/ssl-certificate)
            $this->actingAs($user)
                ->getJson('/api/projects/onboarding/ssl-certificate?domain='.$name)
                ->assertStatus(422)
                ->assertOnlyJsonValidationErrors('domain');
        }

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/domains'));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(User $user, string $tool, array $arguments): array
    {
        config(['sanctum.stateful' => []]);
        $this->app['auth']->forgetGuards();
        $key = (string) app(UserApiTokens::class)->create($user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $this->app['auth']->forgetGuards();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }
}
