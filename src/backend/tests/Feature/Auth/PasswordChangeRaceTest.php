<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\UpdateUserPassword;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * PUT /user/password twice at the same time: both requests check the same
 * current password. The change is written only over the password the request
 * checked, so the one that lost the race is refused.
 */
class PasswordChangeRaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_change_that_lost_the_race_is_refused_and_the_first_password_stays(): void
    {
        $user = User::factory()->create(['password' => 'Old-Password1!']);
        // The second request loaded the user before the first one wrote.
        $stale = User::query()->findOrFail($user->id);

        (new UpdateUserPassword())->update($user, [
            'current_password' => 'Old-Password1!',
            'password' => 'First-Password1!',
            'password_confirmation' => 'First-Password1!',
        ]);

        try {
            (new UpdateUserPassword())->update($stale, [
                'current_password' => 'Old-Password1!',
                'password' => 'Second-Password1!',
                'password_confirmation' => 'Second-Password1!',
            ]);
            $this->fail('The change that lost the race was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame([UpdateUserPassword::CHANGED_MEANWHILE], $e->errors()['current_password'] ?? null);
        }

        $this->assertTrue(Hash::check('First-Password1!', (string) $user->fresh()?->password));
    }

    public function test_a_single_change_still_succeeds_and_updates_the_model(): void
    {
        $user = User::factory()->create(['password' => 'Old-Password1!', 'password_change_required' => true]);

        (new UpdateUserPassword())->update($user, [
            'current_password' => 'Old-Password1!',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ]);

        $this->assertTrue(Hash::check('New-Password1!', (string) $user->password));
        $this->assertFalse($user->isDirty('password'));
        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('New-Password1!', (string) $fresh?->password));
        $this->assertFalse((bool) $fresh?->password_change_required);
    }
}
