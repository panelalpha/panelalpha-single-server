<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A client's two-factor changes and a password reset through the mailed link
 * leave an entry, without a code, a secret or a password in it.
 */
final class AccountSecurityActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_turning_two_factor_on_new_recovery_codes_and_turning_it_off_are_logged(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication')->assertOk();
        // Nothing protects the account until the code confirms it.
        $this->assertSame([], $this->actions());

        $secret = decrypt((string) $user->fresh()?->two_factor_secret);
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:33
        $this->actingAs($user)->postJson('/api/user/confirmed-two-factor-authentication', ['code' => $code])->assertOk();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:33
        $this->actingAs($user)->postJson('/api/user/two-factor-recovery-codes')->assertOk();
        $codes = json_decode(decrypt((string) $user->fresh()?->two_factor_recovery_codes), true);
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->deleteJson('/api/user/two-factor-authentication')->assertOk();
        // Already off: nothing changed.
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->deleteJson('/api/user/two-factor-authentication')->assertOk();

        $this->assertSame(['user.two_factor.confirm', 'user.two_factor.create_recovery_codes', 'user.two_factor.disable'], $this->actions());
        $this->assertSame([$user->id], ActivityLog::query()->distinct()->pluck('user_id')->all());
        $log = ActivityLog::query()->get()->toJson();
        foreach ([$secret, $code, ...(array) $codes] as $sensitive) {
            $this->assertStringNotContainsString('"'.$sensitive.'"', $log);
        }
    }

    public function test_a_wrong_code_and_a_setup_given_up_are_not_logged(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication')->assertOk();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:33
        $this->actingAs($user)->postJson('/api/user/confirmed-two-factor-authentication', ['code' => 'wrong'])->assertUnprocessable();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->deleteJson('/api/user/two-factor-authentication')->assertOk();

        $this->assertSame([], $this->actions());
    }

    public function test_a_reset_through_the_mailed_link_is_logged_for_its_user(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'Old-Password1!']);
        $body = ['token' => Password::broker()->createToken($user), 'email' => 'user@example.com', 'password' => 'New-Password1!', 'password_confirmation' => 'New-Password1!'];

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $this->postJson('/api/reset-password', ['token' => 'wrong'] + $body)->assertUnprocessable();
        $this->assertSame([], $this->actions());
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:295
        $this->postJson('/api/reset-password', $body)->assertOk();

        $entry = ActivityLog::query()->sole();
        $this->assertSame(['user.password.reset', $user->id], [$entry->action, $entry->user_id]);
        $this->assertNotNull($entry->ip_address);
        $this->assertStringNotContainsString('New-Password1!', $entry->toJson());
        $this->assertStringNotContainsString($body['token'], $entry->toJson());
    }

    /**
     * @return list<string>
     */
    private function actions(): array
    {
        return array_values(ActivityLog::query()->orderBy('id')->pluck('action')->all());
    }
}
