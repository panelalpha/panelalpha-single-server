<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\ApiTokensApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Engine-client's `ApiTokensApi` (Engine 2.4.0 REST API tokens) and the REST
 * pass-through `EngineClient::proxyApi()`.
 *
 * Engine: `core/app/Http/Controllers/ApiTokenController.php` (`GET|POST
 * api-tokens`, `GET api-tokens/operations`, `PUT api-tokens/{id}/routes`,
 * `PUT api-tokens/{id}/revoke`, `DELETE api-tokens/{id}`).
 */
final class ApiTokensApiTest extends TestCase
{
    use EngineFixtures;

    private function client(): EngineClient
    {
        return new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|panel-token'));
    }

    private function api(): ApiTokensApi
    {
        return new ApiTokensApi($this->client());
    }

    /**
     * @return array<string, mixed>
     */
    private static function token(array $override = []): array
    {
        return [
            'id' => 9, 'name' => 'deploy-bot', 'routes' => ['GET /projects'], 'projects' => null, 'legacy' => false,
            'expires_at' => null, 'last_used_at' => null, 'revoked_at' => null, 'created_at' => '2026-11-24T00:00:00+00:00',
            ...$override,
        ];
    }

    public function test_the_tokens_are_listed(): void
    {
        // Engine: core/app/Http/Controllers/ApiTokenController.php:39 -> index()
        Http::fake(['engine.example.com/api/api-tokens' => Http::response(['data' => [self::token()]])]);

        $this->assertSame(9, $this->api()->tokens()[0]['id'] ?? null);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET' && $request->url() === self::ENGINE.'/api-tokens');
    }

    public function test_a_token_is_minted_with_only_the_limits_given(): void
    {
        // Engine: core/app/Http/Controllers/ApiTokenController.php:76 -> store()
        Http::fake(['engine.example.com/api/api-tokens' => Http::response(['data' => [...self::token(), 'plain_text_token' => '9|secret']], 201)]);

        $this->api()->createToken('deploy-bot');
        $this->api()->createToken('deploy-bot', '90d', ['GET /projects'], ['site1']);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && $request->data() === ['name' => 'deploy-bot']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->data() === ['name' => 'deploy-bot', 'expires_in' => '90d', 'routes' => ['GET /projects'], 'projects' => ['site1']]);
    }

    public function test_an_empty_operation_list_is_sent_as_it_is(): void
    {
        // Engine: core/app/Http/Controllers/ApiTokenController.php:76 -> store()
        Http::fake(['engine.example.com/api/api-tokens' => Http::response(['data' => [...self::token(['routes' => []]), 'plain_text_token' => '9|secret']], 201)]);

        $this->api()->createToken('deploy-bot', null, []);

        Http::assertSent(static fn (Request $request): bool => $request->data() === ['name' => 'deploy-bot', 'routes' => []]);
    }

    public function test_the_operations_are_read(): void
    {
        // Engine: core/app/Http/Controllers/ApiTokenController.php:120 -> operations()
        Http::fake(['engine.example.com/api/api-tokens/operations' => Http::response(['data' => [
            ['key' => 'GET /projects', 'group' => 'projects', 'method' => 'GET', 'path' => '/projects', 'access' => 'read', 'deletes' => false, 'project_scoped' => false],
        ]])]);

        $this->assertSame('GET /projects', $this->api()->operations()[0]['key'] ?? null);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function missingOperations(): array
    {
        return ['no route' => [404], 'a route for another verb' => [405]];
    }

    #[DataProvider('missingOperations')]
    public function test_an_engine_without_the_operations_list_answers_null(int $status): void
    {
        // Defensive (not an Engine shape): an Engine before the operations list has no such route
        Http::fake(['engine.example.com/api/api-tokens/operations' => Http::response(['message' => 'Not here.'], $status)]);

        $this->assertNull($this->api()->operations());
    }

    public function test_another_operations_failure_is_raised(): void
    {
        // Defensive (not an Engine shape): the Engine fails
        Http::fake(['engine.example.com/api/api-tokens/operations' => Http::response(['message' => 'Boom.'], 500)]);

        $this->expectException(\PanelAlpha\EngineClient\Exceptions\EngineRequestException::class);
        $this->api()->operations();
    }

    public function test_routes_revoke_and_delete_reach_the_token(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/ApiTokenController.php:150 -> updateRoutes()
            'engine.example.com/api/api-tokens/9/routes' => Http::response(['data' => self::token(['routes' => null])]),
            // Engine: core/app/Http/Controllers/ApiTokenController.php:175 -> revoke()
            'engine.example.com/api/api-tokens/9/revoke' => Http::response(['data' => self::token(['revoked_at' => '2026-11-24T01:00:00+00:00'])]),
            // Engine: core/app/Http/Controllers/ApiTokenController.php:199 -> destroy()
            'engine.example.com/api/api-tokens/9' => Http::response(['data' => ['id' => 9]]),
        ]);

        $this->assertNull($this->api()->setTokenRoutes(9, null)['routes']);
        $this->assertNotNull($this->api()->revokeToken(9)['revoked_at']);
        $this->assertSame(['id' => 9], $this->api()->deleteToken(9));

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::ENGINE.'/api-tokens/9/routes' && $request->data() === ['routes' => null]);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PUT' && $request->url() === self::ENGINE.'/api-tokens/9/revoke');
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::ENGINE.'/api-tokens/9');
    }

    public function test_the_rest_pass_through_sends_the_callers_token_and_keeps_an_engine_error(): void
    {
        // Engine: core/app/Providers/RouteServiceProvider.php:44 -> the `api` routes refuse a token outside its operations
        Http::fake(['engine.example.com/api/projects*' => Http::response(['message' => 'This token may not call this operation.'], 403)]);

        $response = $this->client()->proxyApi('GET', 'projects?page=2', '9|caller-secret', ['headers' => ['Accept' => 'application/json']]);

        $this->assertSame(403, $response->status());
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/projects?page=2'
            && $request->hasHeader('Authorization', 'Bearer 9|caller-secret'));
        Http::assertNotSent(static fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer 1|panel-token'));
    }
}
