<?php

namespace Tests\Feature\Community;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\Community\Http\Controllers\NoInvitationsController;
use Tests\TestCase;

/**
 * Invitations are the paid edition's. The Client Area's `/accept-invite` page
 * asks `POST /accept-invitation` on every panel, so the Community panel answers
 * the paid route's 422 for an unknown invitation rather than a 404.
 */
class NoInvitationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_accepting_an_invitation_without_invitations_is_the_invalid_invitation_422(): void
    {
        foreach ([[], ['token' => 'abc123']] as $body) {
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:419
            $this->postJson('/api/accept-invitation', $body)
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (the "Invalid Invitation" card on any error)
                ->assertJsonPath('message', NoInvitationsController::INVALID);
        }
    }
}
