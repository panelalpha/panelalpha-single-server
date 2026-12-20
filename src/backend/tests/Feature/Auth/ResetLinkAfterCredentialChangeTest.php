<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * A reset link is keyed by the address it was mailed to, so it must not
 * outlive that address, the password it replaces or the account: otherwise it
 * resets whoever holds the address next.
 */
class ResetLinkAfterCredentialChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_link_does_not_reset_the_account_that_takes_over_its_address(): void
    {
        $previous = User::factory()->create(['email' => 'shared@example.com', 'password' => 'Previous-Password1!']);
        $next = User::factory()->create(['email' => 'next@example.com', 'password' => 'Next-Password1!']);
        $token = Password::broker()->createToken($previous);

        $this->changeEmail($previous, 'moved@example.com', 'Previous-Password1!');
        $this->changeEmail($next, 'shared@example.com', 'Next-Password1!');

        $this->resetWith($token, 'shared@example.com')->assertStatus(422);

        $this->assertTrue(Hash::check('Next-Password1!', (string) $next->fresh()?->password));
    }

    public function test_an_email_change_spends_the_link_of_the_old_address(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com', 'password' => 'Old-Password1!']);
        Password::broker()->createToken($user);

        $this->changeEmail($user, 'new@example.com', 'Old-Password1!');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'old@example.com']);
    }

    public function test_a_password_change_spends_the_link(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'Old-Password1!']);
        $token = Password::broker()->createToken($user);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        $this->actingAs($user)->putJson('/api/user/password', [
            'current_password' => 'Old-Password1!',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])->assertOk();

        $this->resetWith($token, 'user@example.com')->assertStatus(422);
        $this->assertTrue(Hash::check('New-Password1!', (string) $user->fresh()?->password));
    }

    public function test_a_deleted_account_takes_its_link_along(): void
    {
        $user = User::factory()->create(['email' => 'gone@example.com']);
        Password::broker()->createToken($user);

        $user->delete();

        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'gone@example.com')->count());
    }

    public function test_an_unrelated_profile_change_keeps_the_link(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'Old-Password1!']);
        $token = Password::broker()->createToken($user);

        $user->forceFill(['first_name' => 'Renamed', 'remember_token' => 'rotated'])->save();

        $this->resetWith($token, 'user@example.com')->assertOk();
    }

    private function changeEmail(User $user, string $email, string $password): void
    {
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        $this->actingAs($user)
            ->putJson('/api/user/edit/email', ['email' => $email, 'password' => $password])
            ->assertOk();
    }

    private function resetWith(string $token, string $email): \Illuminate\Testing\TestResponse
    {
        $this->app->make('auth')->forgetGuards();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        return $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $email,
            'password' => 'Chosen-Password1!',
            'password_confirmation' => 'Chosen-Password1!',
        ]);
    }
}
