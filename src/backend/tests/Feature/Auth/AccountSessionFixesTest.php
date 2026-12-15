<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\UserAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Accounts and sessions on Community: e-mail changes, 2FA confirmation,
 * Forget Device, the password reset and the throttles around them.
 */
final class AccountSessionFixesTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://'.TestNetwork::LOOPBACK.':9080';

    public function test_an_email_change_to_a_unicode_look_alike_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'fresh7qa@example.com']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        $this->actingAs($user)->withHeader('Origin', self::ORIGIN)
            ->putJson('/api/user/edit/email', ['email' => "fresh7q\u{0430}@example.com", 'password' => 'password'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA shows `errors.email[0]`)
            ->assertJsonValidationErrors(['email']);
        $this->assertSame('fresh7qa@example.com', $user->fresh()?->email);

        // An ASCII address still changes.
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        $this->actingAs($user)->withHeader('Origin', self::ORIGIN)
            ->putJson('/api/user/edit/email', ['email' => 'New.Address@example.com', 'password' => 'password'])
            ->assertOk();
        $this->assertSame('new.address@example.com', $user->fresh()?->email);
    }

    public function test_confirming_two_factor_ends_the_other_sessions_and_rotates_the_remember_token(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create(['remember_token' => 'pre-2fa-remember-token']);
        DB::table('sessions')->insert([
            'id' => 'pre-2fa-session',
            'user_id' => $user->id,
            'ip_address' => TestNetwork::public(10),
            'user_agent' => 'OtherBrowser/1.0',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ]);
        $this->withHeader('Origin', self::ORIGIN)->withSession(['auth.password_confirmed_at' => time()]);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication')->assertOk();
        $this->assertSame('pre-2fa-remember-token', $user->fresh()?->remember_token);
        $code = app(Google2FA::class)->getCurrentOtp(decrypt((string) $user->fresh()?->two_factor_secret));

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:33
        $this->actingAs($user)->postJson('/api/user/confirmed-two-factor-authentication', ['code' => $code])->assertOk();

        $this->assertNotSame('pre-2fa-remember-token', $user->fresh()?->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'pre-2fa-session']);
    }

    public function test_forgetting_a_device_ends_its_sessions_whose_browser_version_changed(): void
    {
        $user = User::factory()->create();
        $parsed = UserAgent::parse('Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0');
        // The precondition: both versions are the same browser and device in the list.
        $this->assertSame($parsed, UserAgent::parse('Mozilla/5.0 (X11; Linux x86_64; rv:120.0) Gecko/20100101 Firefox/120.0'));
        DB::table('sessions')->insert([
            'id' => 'session-newer-browser',
            'user_id' => $user->id,
            'ip_address' => TestNetwork::public(7),
            'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ]);
        $deviceId = DB::table('devices')->insertGetId([
            'authenticatable_type' => $user::class,
            'authenticatable_id' => $user->id,
            'ip_address' => TestNetwork::public(7),
            'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:120.0) Gecko/20100101 Firefox/120.0',
            'browser' => $parsed['browser'],
            'device' => $parsed['device'],
            'last_login' => now(),
        ]);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:86
        $this->actingAs($user)->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/user/device/forget', ['deviceId' => $deviceId])
            ->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'session-newer-browser']);
    }

    public function test_the_password_reset_finds_the_account_whatever_the_case_of_the_address(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'fresh7qa@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $this->postJson('/api/forgot-password', ['email' => ' FRESH7QA@EXAMPLE.COM '])->assertOk();
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'fresh7qa@example.com']);

        $token = Password::broker()->createToken($user);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'FRESH7QA@EXAMPLE.COM',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])
            ->assertOk();
    }

    public function test_a_nul_byte_in_the_new_password_is_a_422_and_keeps_the_link(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com']);
        $token = Password::broker()->createToken($user);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'user@example.com',
            'password' => "Aa1!Aa1!\0x",
            'password_confirmation' => "Aa1!Aa1!\0x",
        ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:456 (the error alert; the 2.X CA falls back to `errors.password[0]`)
            ->assertJsonValidationErrors(['password']);

        // The link still works.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'user@example.com',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])->assertOk();
    }

    public function test_oauth_token_traffic_does_not_throttle_the_reset_form(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'user@example.com']);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->postJson('/oauth/token', ['grant_type' => 'nope']);
        }

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])
            ->assertOk();
    }

    public function test_the_unused_device_grant_pages_are_not_a_500(): void
    {
        $this->get('/oauth/device')->assertNotFound();
        $this->get('/oauth/device/authorize')->assertNotFound();
    }

    public function test_confirm_password_with_a_list_is_a_422(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        $this->actingAs($user)->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/user/confirm-password', ['password' => ['x']])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/PasswordConfirmModal.vue:97 (the CA shows the error alert)
            ->assertJsonValidationErrors(['password']);
    }

    public function test_broken_invitation_links_do_not_lock_the_login(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:419 (posted on page load)
            $this->postJson('/api/accept-invitation', ['email' => 'owner@example.com', 'token' => 'bad']);
        }

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->withHeader('Origin', self::ORIGIN)->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk();
    }
}
