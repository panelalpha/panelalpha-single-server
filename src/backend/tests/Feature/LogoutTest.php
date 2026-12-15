<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * @see packages/api/routes/api.php:135 (old /logout)
 * @see packages/client-area/src/apis/Auth.js:273
 */
class LogoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_logout_forgets_the_session_and_returns_success(): void
    {
        $user = User::factory()->create();

        // Origin makes Sanctum's stateful middleware start the session.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:266
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:613 (the CA clears local state on success)
        $this->actingAs($user)
            ->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/logout')
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertGuest();
    }

    public function test_logout_requires_authentication(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:266
        $this->postJson('/api/logout')->assertUnauthorized();
    }
}
