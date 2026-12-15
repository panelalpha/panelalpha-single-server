<?php

namespace Tests\Feature\ClientArea\Activity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A user's sign-in, sign-out and account changes are logged under the names the
 * Admin Area's "Logins" and account groups list (`user.login`, `user.logout`, `user.account.*`).
 */
final class AccountActivityTest extends TestCase
{
    use RefreshDatabase;

    private const string ORIGIN = 'http://'.TestNetwork::LOOPBACK.':9080';

    public function test_a_sign_in_and_a_sign_out_are_logged(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'password123']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->withHeader('Origin', self::ORIGIN)->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'password123'])->assertOk();
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:266
        $this->withHeader('Origin', self::ORIGIN)->postJson('/api/logout')->assertOk();

        $this->assertSame(
            [['user.login', $user->id], ['user.logout', $user->id]],
            ActivityLog::query()->orderBy('id')->get()->map(static fn (ActivityLog $entry): array => [$entry->action, $entry->user_id])->all(),
        );
    }

    public function test_a_sign_in_through_two_factor_is_logged_once_the_code_is_right(): void
    {
        $secret = app(Google2FA::class)->generateSecretKey();
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'Valid-Password1!',
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->withHeader('Origin', self::ORIGIN)->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'Valid-Password1!'])->assertOk();
        // Not signed in yet: nothing.
        $this->assertSame(0, ActivityLog::query()->count());

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        $this->withHeader('Origin', self::ORIGIN)->postJson('/api/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertNoContent();

        $this->assertSame([['user.login', $user->id]], ActivityLog::query()->get()->map(static fn (ActivityLog $entry): array => [$entry->action, $entry->user_id])->all());
    }

    public function test_an_email_and_a_password_change_are_logged_without_their_values(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        $this->actingAs($user)->withHeader('Origin', self::ORIGIN)->putJson('/api/user/edit/email', ['email' => 'new@example.com', 'password' => 'password'])->assertOk();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        $password = $this->actingAs($user)->withHeader('Origin', self::ORIGIN)->putJson('/api/user/password', [
            'current_password' => 'password',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ]);
        $this->assertTrue($password->isSuccessful(), (string) $password->getContent());

        $entries = ActivityLog::query()->orderBy('id')->get();
        $this->assertSame(
            [['user.account.email_update', $user->id], ['user.account.password_update', $user->id]],
            $entries->map(static fn (ActivityLog $entry): array => [$entry->action, $entry->user_id])->all(),
        );
        $this->assertStringNotContainsString('New-Password1!', (string) json_encode($entries->toArray()));
    }
}
