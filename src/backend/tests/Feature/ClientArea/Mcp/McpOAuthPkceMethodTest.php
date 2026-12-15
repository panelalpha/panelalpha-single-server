<?php

namespace Tests\Feature\ClientArea\Mcp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The discovery document advertises `S256` as the only PKCE method
 * (`code_challenge_methods_supported`), so `GET /oauth/authorize` refuses any
 * other method with 400 `invalid_request` before the consent page or the
 * sign-in page: `plain` (which the authorization server would take, and which
 * it also assumes for a challenge sent without a method) and an unknown one,
 * for a guest as for a signed-in user.
 */
class McpOAuthPkceMethodTest extends TestCase
{
    use McpOAuthFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcpOAuth();
    }

    private function authorizeWith(string $clientId, ?string $method): string
    {
        return '/oauth/authorize?'.http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_challenge' => $this->challenge(),
            'code_challenge_method' => $method,
            'state' => 'xyz',
            'scope' => 'mcp:use',
        ], static fn (?string $value): bool => $value !== null));
    }

    /**
     * @return array<string, array{bool, string|null}>
     */
    public static function refusedMethods(): array
    {
        return [
            'guest, plain' => [false, 'plain'],
            'guest, unknown method' => [false, 'XS512'],
            'signed in, plain' => [true, 'plain'],
            'signed in, a challenge without a method' => [true, null],
            // The authorization server refuses this one itself once the user is signed in.
            'signed in, unknown method' => [true, 'XS512'],
        ];
    }

    #[DataProvider('refusedMethods')]
    public function test_a_method_other_than_s256_is_refused_before_consent_or_sign_in(bool $signedIn, ?string $method): void
    {
        $clientId = $this->registerClient();
        if ($signedIn) {
            $this->actingAs(User::factory()->create());
        }

        $response = $this->mcpClient('GET', $this->authorizeWith($clientId, $method));

        $response->assertStatus(400);
        $this->assertSame('invalid_request', $response->json('error'));
        $this->assertNull($response->headers->get('Location'));
    }

    public function test_s256_still_reaches_the_sign_in_page_and_the_consent_page(): void
    {
        $clientId = $this->registerClient();

        $this->mcpClient('GET', $this->authorizeWith($clientId, 'S256'))
            ->assertRedirectContains('/connect-ai/authorize?resume=');

        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeWith($clientId, 'S256'))
            ->assertRedirect('http://localhost/connect-ai/authorize');
    }
}
