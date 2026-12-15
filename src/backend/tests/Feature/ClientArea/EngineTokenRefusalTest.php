<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Tests\TestCase;

/**
 * An Engine that refuses the panel's token (401) bans the panel's address
 * after 5 refused calls in 10 minutes. The panel sends a refused token again
 * only once per wait, a new token at once, and a client gets the
 * unreachable-server answer instead of the Engine's "Unauthenticated.".
 */
final class EngineTokenRefusalTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_refused_token_is_sent_once_until_the_wait_is_over(): void
    {
        // Engine: core/app/Http/Middleware/Authenticate.php:15-23 -> a refused token, 401 {message: Unauthenticated.}
        Http::fake(['engine.example.com/api/*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        foreach (range(1, 9) as $_) {
            $refusal = $this->refusal($this->client());
            $this->assertSame(401, $refusal->engineStatus);
            $this->assertSame('Unauthenticated.', $refusal->engineMessage);
        }
        Http::assertSentCount(1);

        $this->travel(599)->seconds();
        $this->refusal($this->client());
        Http::assertSentCount(1);

        // Once the wait is over the token is tried again, once.
        $this->travel(2)->seconds();
        $this->refusal($this->client());
        $this->refusal($this->client());
        Http::assertSentCount(2);
    }

    public function test_an_accepted_token_is_sent_again_at_once(): void
    {
        // Engine: core/app/Http/Controllers/SystemController.php:42 -> info, and the refusal before it
        Http::fake(['engine.example.com/api/system/info' => Http::sequence()
            // Engine: core/app/Http/Middleware/Authenticate.php:15-23 -> a refused token, 401 {message: Unauthenticated.}
            ->push(['message' => 'Unauthenticated.'], 401)
            // Engine: core/app/Http/Controllers/SystemController.php:42 -> info
            ->whenEmpty(Http::response(['data' => ['version' => '2.5.0']])),
        ]);

        $this->refusal($this->client());
        $this->refusal($this->client());
        Http::assertSentCount(1);

        $this->travel(601)->seconds();
        $this->assertSame('2.5.0', $this->client()->get('system/info')->json('data.version'));
        $this->assertSame('2.5.0', $this->client()->get('system/info')->json('data.version'));
        Http::assertSentCount(3);
    }

    public function test_a_new_token_is_sent_at_once(): void
    {
        Http::fake(static function (Request $request) {
            if ($request->hasHeader('Authorization', 'Bearer 2|new-token')) {
                // Engine: core/app/Http/Controllers/SystemController.php:42 -> info
                return Http::response(['data' => ['version' => '2.5.0']]);
            }

            // Engine: core/app/Http/Middleware/Authenticate.php:15-23 -> a refused token, 401 {message: Unauthenticated.}
            return Http::response(['message' => 'Unauthenticated.'], 401);
        });

        $this->refusal($this->client());

        $this->assertSame('2.5.0', $this->client('2|new-token')->get('system/info')->json('data.version'));
    }

    public function test_a_client_gets_the_unreachable_server_answer_for_a_refused_token(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // Engine: core/app/Http/Middleware/Authenticate.php:15-23 -> a refused token, 401 {message: Unauthenticated.}
        Http::fake(['engine.example.com/api/projects/site1/cron-jobs*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        foreach (range(1, 3) as $_) {
            // CA: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:40
            $response = $this->actingAs($user)->getJson("/api/server-accounts/{$application->id}/cron-jobs");

            $response->assertStatus(503);
            // CA reads: src/frontend/client-area/src/views/hosting/cron/cron.api.ts:40 (one sentence, no Engine internals)
            $this->assertSame(json_encode(['message' => EngineText::SAFE_UNAVAILABLE]), $response->getContent());
        }

        $this->assertCount(1, Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/cron-jobs')));
    }

    private function client(string $token = '1|test-token'): EngineClient
    {
        return new EngineClient(new EngineConnection(1, 'https://engine.example.com/api/', $token));
    }

    private function refusal(EngineClient $client): EngineRequestException
    {
        try {
            $client->get('system/info');
        } catch (EngineRequestException $e) {
            return $e;
        }

        $this->fail('The Engine call was not refused.');
    }
}
