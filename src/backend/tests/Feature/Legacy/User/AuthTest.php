<?php

namespace Tests\Feature\Legacy\User;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The 1.x panel's sign-in tests.
 */
class AuthTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_user_login(): void
    {
        $user = User::factory()->create([
            'email' => 'legacy-user@example.com',
            'password' => 'password123',
        ]);

        $this->assertGuest();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->post('/api/login', [
                'email' => $user->email,
                'password' => 'password123',
            ]);

        $response->assertStatus(200);

        $this->assertAuthenticated();
    }

    public function test_user_logout(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);
        $this->assertAuthenticated();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:266
        $response = $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->post('/api/logout');

        $this->assertGuest();
        $response->assertStatus(200);
    }

    public function test_user_websocket_connect(): void
    {
        // The authenticated channel side is covered by BroadcastingAuthTest (POST /broadcasting/auth).
        $this->markTestSkipped('Legacy N/A: raw websocket handshake, no CA route');
    }
}
