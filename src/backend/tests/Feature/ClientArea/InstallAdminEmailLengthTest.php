<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `admin_email` on the WordPress install is capped at 255 like the form's other strings.
 */
final class InstallAdminEmailLengthTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_email_longer_than_255_characters_is_refused(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install)
        $this->actingAs($user)
            ->postJson('/api/projects/install', ['admin_email' => str_repeat('a', 250).'@example.com'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:407 (the install call's error alert)
            ->assertJsonValidationErrors('admin_email');
    }
}
