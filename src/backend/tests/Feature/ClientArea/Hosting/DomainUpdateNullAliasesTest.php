<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `aliases: null` in a domain update is refused: the Engine reads it as an empty
 * list and would remove every alias, the automatic `www.` one too. `[]` stays
 * the way to clear the list, and an update without the field leaves it alone.
 */
final class DomainUpdateNullAliasesTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_null_aliases_are_refused_and_nothing_reaches_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", ['aliases' => null])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-53
            ->assertOnlyJsonValidationErrors('aliases');

        $result = $this->toolCall($user, 'domain_update', ['name' => 'site1', 'domain' => 'site1.example.com', 'aliases' => null]);
        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    public function test_an_empty_list_still_clears_the_aliases_and_a_missing_one_is_not_sent(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:373 -> update
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        foreach ([['aliases' => []], ['force_https_redirect' => true]] as $body) {
            $this->actingAs($user)
                // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
                ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", $body)
                ->assertOk();

            Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->data() === $body);
        }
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
