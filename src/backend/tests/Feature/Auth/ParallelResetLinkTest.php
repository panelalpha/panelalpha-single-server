<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Two "send the reset link" requests at once for one address (a double click)
 * both get the neutral answer: the broker deletes the address's token row and
 * inserts a new one, not atomically, so the second insert hits the table's
 * one-row-per-address key.
 *
 * The race is replayed on SQLite with a trigger: when the request deletes the
 * old row, the parallel request's row appears, as it does between the delete
 * and the insert.
 */
final class ParallelResetLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_reset_link_request_that_loses_the_race_gets_the_neutral_answer(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'user@example.com']);
        // An older token, past the broker's 60 s throttle, so the request replaces it.
        DB::table('password_reset_tokens')->insert(['email' => 'user@example.com', 'token' => 'old', 'created_at' => now()->subMinutes(5)]);
        DB::unprepared("CREATE TRIGGER parallel_reset_link AFTER DELETE ON password_reset_tokens
            BEGIN INSERT INTO password_reset_tokens (email, token, created_at) VALUES (OLD.email, 'parallel', datetime('now')); END");

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        // CA reads: src/frontend/client-area/src/views/auth/login/forgot-password-outcome.ts:46 (`message`)
        $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])
            ->assertOk()
            ->assertJsonStructure(['message']);

        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'user@example.com', 'token' => 'parallel']);
    }
}
