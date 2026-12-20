<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two users changing to the same free address at the same time both pass the
 * uniqueness rule; the one whose save loses on the unique index is answered as
 * any taken address is.
 */
final class EmailChangeRaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_address_taken_between_the_check_and_the_save_answers_422(): void
    {
        $user = User::factory()->create(['email' => 'mine@example.com', 'password' => 'password123']);
        $this->takeAddressJustBeforeTheSave($user, 'free@example.com');

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA shows `errors.email[0]`)
        $this->actingAs($user)
            ->putJson('/api/user/edit/email', ['email' => 'free@example.com', 'password' => 'password123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email' => 'The email has already been taken.']);

        $this->assertSame('mine@example.com', $user->fresh()->email);
    }

    /**
     * The other request's save, landing after this request's validation.
     */
    private function takeAddressJustBeforeTheSave(User $user, string $email): void
    {
        $taken = false;
        User::saving(static function (User $saving) use ($user, $email, &$taken): void {
            if ($taken || ! $saving->is($user)) {
                return;
            }
            $taken = true;
            User::factory()->create(['email' => $email]);
        });
    }
}
