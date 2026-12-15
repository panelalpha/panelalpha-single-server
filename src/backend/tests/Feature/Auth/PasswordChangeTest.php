<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\UpdateUserPassword;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * PUT /user/password. The change is rate-limited and held to the single
 * panel-user password policy.
 * @see packages/api/routes/api.php:717 (old /user/edit); the profile-change rules
 */
class PasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_changing_the_password_requires_the_current_one(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA shows `errors.password[0]`,
        // which the old panel never sets, else the top-level `message` it falls back to)
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'current_password' => 'wrong-password',
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password')
            ->assertJsonPath('message', 'The provided password does not match your current password.');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_a_current_password_that_is_not_a_string_is_refused_not_a_server_error(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);

        foreach ([['old-password'], ['a' => 'b'], 12345] as $current) {
            // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
            // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (`errors`, else `message`)
            $this->actingAs($user)
                ->putJson('/api/user/password', [
                    'current_password' => $current,
                    'password' => 'New-Password1!',
                    'password_confirmation' => 'New-Password1!',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('current_password');
        }

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_changing_the_password_succeeds(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:613 (the CA's success alert)
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'current_password' => 'old-password',
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertTrue(Hash::check('New-Password1!', $user->fresh()->password));
    }

    public function test_a_new_password_over_72_bytes_is_refused(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);
        $long = 'Aa1!'.str_repeat('b', 69);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (`errors.password[0]`)
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'current_password' => 'old-password',
                'password' => $long,
                'password_confirmation' => $long,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_password_change_clears_password_change_required(): void
    {
        $user = User::factory()->create([
            'password' => 'old-password',
            'password_change_required' => true,
        ]);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'current_password' => 'old-password',
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ])
            ->assertOk();

        $this->assertFalse($user->fresh()->password_change_required);
    }

    public function test_generated_password_user_sets_a_password_without_the_current_one(): void
    {
        $user = User::factory()->create(['password_generated' => true]);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:613 (the CA's success alert)
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $user->refresh();
        $this->assertTrue(Hash::check('New-Password1!', $user->password));
        $this->assertFalse($user->password_generated);
    }

    public function test_generated_password_user_still_needs_a_valid_new_password(): void
    {
        $user = User::factory()->create(['password_generated' => true]);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA shows `errors.password[0]`)
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'password' => 'weak',
                'password_confirmation' => 'weak',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertTrue($user->fresh()->password_generated);
    }

    public function test_normal_user_still_needs_the_current_password(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA shows `errors.password[0]`)
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_password_change_requires_authentication(): void
    {
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        $this->putJson('/api/user/password', [
            'current_password' => 'x',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])->assertUnauthorized();
    }

    public function test_the_current_password_is_refused_as_the_new_one(): void
    {
        $user = User::factory()->create(['password' => 'Old-Password1!']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA shows `errors.password[0]`)
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'current_password' => 'Old-Password1!',
                'password' => 'Old-Password1!',
                'password_confirmation' => 'Old-Password1!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password')
            ->assertJsonPath('errors.password.0', UpdateUserPassword::SAME_AS_CURRENT);

        $this->assertSame($user->password, $user->fresh()->password);
    }

    public function test_a_wrong_current_password_does_not_say_whether_the_new_one_matches(): void
    {
        $user = User::factory()->create(['password' => 'Old-Password1!']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA shows `errors.password[0]`, else `message`)
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'current_password' => 'wrong-password',
                'password' => 'Old-Password1!',
                'password_confirmation' => 'Old-Password1!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password')
            ->assertJsonMissingValidationErrors('password');
    }

    public function test_the_current_password_check_is_throttled(): void
    {
        $user = User::factory()->create(['password' => 'Old-Password1!']);

        // Six wrong guesses a minute, like POST /user/confirm-password; the
        // seventh is refused before the password is checked, even the right one.
        for ($i = 0; $i < 6; $i++) {
            // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
            $this->actingAs($user)
                ->putJson('/api/user/password', [
                    'current_password' => 'wrong-password-'.$i,
                    'password' => 'New-Password1!',
                    'password_confirmation' => 'New-Password1!',
                ])
                ->assertStatus(422);
        }

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'current_password' => 'Old-Password1!',
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ])
            ->assertStatus(429);

        $this->assertTrue(Hash::check('Old-Password1!', $user->fresh()->password));

        // The bucket is the user's own: another account still gets its answer.
        $other = User::factory()->create(['password' => 'Other-Password1!']);
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        $this->actingAs($other)
            ->putJson('/api/user/password', [
                'current_password' => 'wrong-password',
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ])
            ->assertStatus(422);
    }
}
