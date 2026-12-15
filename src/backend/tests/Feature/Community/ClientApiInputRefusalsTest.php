<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Http\Presenters\DomainPresenter;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A token `kind` that is not `rest` or `mcp` is a
 * 422 on `kind`, an MCP `arguments` that is not an object is refused instead
 * of run as `{}`, a route id the route's own constraint refuses names the
 * argument instead of the panel's routing text, and a domain added without
 * SSL is listed as such and offers no SSL edit.
 */
final class ClientApiInputRefusalsTest extends TestCase
{
    use EngineFixtures;
    use FakesApiAccessEngine;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->configureEngine();
        $this->fakeApiAccessEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
    }

    public function test_a_token_kind_that_is_not_rest_or_mcp_is_a_422_on_kind_with_rest_off(): void
    {
        // The paid editions' policy with the admin's REST switch off (PlanUserApiPolicy, `user-api.rest-enabled`
        // defaults to off): REST is refused, MCP is on.
        app()->instance(UserApiPolicy::class, new class implements UserApiPolicy
        {
            public function enabled(PanelUser $user, string $kind): bool
            {
                return $kind === UserApiKind::MCP;
            }

            public function refusal(PanelUser $user, string $kind): ?string
            {
                return $this->enabled($user, $kind) ? null : 'The client REST API is turned off for this panel.';
            }

            public function enabledForProject(PanelUser $user, Application $application, string $kind): bool
            {
                return $this->enabled($user, $kind);
            }

            public function enabledForService(PanelUser $user, int $serviceId, string $kind): bool
            {
                return $this->enabled($user, $kind);
            }

            public function active(PanelUser $user): bool
            {
                return true;
            }
        });
        $this->actingAs($this->owner);

        foreach ([['kind' => 'MCP'], ['kind' => 'bogus'], []] as $kind) {
            // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
            $this->postJson('/api/user-api/tokens', [...$kind, 'name' => 'CI'])
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the field error shows)
                ->assertJsonValidationErrors(['kind']);
        }

        // A REST key is still refused while REST is off, and an MCP key still made.
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'rest', 'name' => 'CI'])->assertForbidden();
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $this->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'Claude'])->assertCreated();
    }

    public function test_mcp_arguments_that_are_not_an_object_are_refused(): void
    {
        $key = $this->mcpKey();

        foreach (['x', 5, ['a', 'b']] as $arguments) {
            $answer = $this->rpc($key, ['name' => 'project_list', 'arguments' => $arguments]);
            $this->assertSame(-32602, $answer['error']['code'] ?? null, (string) json_encode($answer));
            $this->assertSame('Invalid params: `arguments` must be an object.', $answer['error']['message'] ?? null);
        }

        // One call of execute_tools with such arguments is refused, not run with its defaults.
        $answer = $this->rpc($key, ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => 'project_list', 'arguments' => 'x']]]]);
        $this->assertTrue($answer['result']['isError'] ?? null, (string) json_encode($answer));
        $this->assertStringContainsString('The `arguments` of project_list must be an object.', (string) json_encode($answer['result']['content'] ?? null));
    }

    /**
     * The published schema of a `calls[]` item is `{name, arguments}` with
     * `additionalProperties: false`: a call with another member is refused and not run.
     */
    public function test_an_execute_tools_call_with_another_member_is_refused(): void
    {
        $key = $this->mcpKey();

        $answer = $this->rpc($key, ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => 'project_list', 'arguments' => [], 'evil' => 1]]]]);
        $this->assertTrue($answer['result']['isError'] ?? null, (string) json_encode($answer));
        $content = (string) json_encode($answer['result']['content'] ?? null);
        $this->assertStringContainsString('takes only `name` and `arguments`; project_list also has `evil`', $content);
    }

    public function test_an_mcp_route_id_the_route_refuses_names_the_argument(): void
    {
        $key = $this->mcpKey();

        foreach ([-1, '1.5', 'abc'] as $serviceId) {
            $answer = $this->rpc($key, ['name' => 'service_domain_create', 'arguments' => ['service_id' => $serviceId, 'domain' => 'neg.example.com']]);
            $text = (string) ($answer['result']['content'][0]['text'] ?? '');
            $this->assertTrue($answer['result']['isError'] ?? null, (string) json_encode($answer));
            $this->assertStringNotContainsString('could not be found', $text);
            $this->assertStringContainsString('`service_id` must be a whole number of 0 or more.', $text);
        }
    }

    public function test_a_domain_added_without_ssl_is_listed_without_ssl_and_offers_no_ssl_edit(): void
    {
        $presenter = new DomainPresenter;
        // Engine: core/app/Http/Resources/DomainResource.php:32 -> details.ssl_disabled
        $off = $presenter->present(['id' => 2, 'domain' => 'nossl.example.com', 'type' => 'addon', 'details' => ['ssl_disabled' => true, 'https_ports' => []]]);
        // Engine: core/app/Http/Resources/DomainResource.php:32 -> details.ssl_disabled
        $on = $presenter->present(['id' => 3, 'domain' => 'ssl.example.com', 'type' => 'addon', 'details' => ['ssl_disabled' => false]]);

        $this->assertTrue($off['ssl_disabled']);
        $this->assertFalse($off['capabilities']['can_manage_ssl']);
        $this->assertFalse($on['ssl_disabled']);
        $this->assertTrue($on['capabilities']['can_manage_ssl']);
    }

    private function mcpKey(): string
    {
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: Settings → API calls the user token routes; its SPA is built against them)
        $created = $this->actingAs($this->owner)->postJson('/api/user-api/tokens', ['kind' => 'mcp', 'name' => 'Claude'])->assertCreated();
        $this->app['auth']->forgetGuards();

        // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147 (new: the API tab shows the key once)
        return (string) $created->json('data.plain_text_token');
    }

    /**
     * One `tools/call` on `<panel>/mcp`, its whole JSON-RPC answer.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function rpc(string $key, array $params): array
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) json_decode((string) end($lines), true);
    }
}
