<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\PendingRecoveryCodeController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * After a backup-code sign-in the Client Area shows a new set of backup codes.
 * The codes in use stay valid until the user confirms the new set was saved:
 * a tab closed before that must not leave the user with dead printed codes.
 */
class PendingRecoveryCodesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function userWithTwoFactor(): User
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
        app(GenerateNewRecoveryCodes::class)($user);

        return $user->fresh() ?? $user;
    }

    public function test_a_backup_code_sign_in_keeps_the_old_codes_until_the_new_set_is_confirmed(): void
    {
        $user = $this->userWithTwoFactor();
        $old = $user->recoveryCodes();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:228
        $this->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'password123'])->assertOk();
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:236
        $this->postJson('/api/two-factor-challenge', ['recovery_code' => $old[0]])->assertNoContent();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:246
        // CA reads: src/frontend/client-area/src/shared/ui/auth-frame/RecoveryCodeBox.vue:8
        $shown = $this->getJson('/api/user/two-factor-recovery-codes/pending')->assertOk()->assertJsonCount(8)->json();
        $this->assertIsArray($shown);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:246
        $this->assertSame($shown, $this->getJson('/api/user/two-factor-recovery-codes/pending')->json());

        // Not saved yet: the unused printed codes still sign in.
        $this->assertContains($old[1], $user->fresh()?->recoveryCodes() ?? []);
        $this->assertNotContains($shown[0], $user->fresh()?->recoveryCodes() ?? []);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:253
        $this->postJson('/api/user/two-factor-recovery-codes/pending')->assertNoContent();

        $this->assertSame($shown, $user->fresh()?->recoveryCodes());
    }

    public function test_confirming_without_a_shown_set_changes_nothing(): void
    {
        $user = $this->userWithTwoFactor();
        $old = $user->recoveryCodes();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:253
        $this->actingAs($user)->postJson('/api/user/two-factor-recovery-codes/pending')
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:684 (`getErrorMessage`)
            ->assertJsonPath('message', PendingRecoveryCodeController::NOTHING_PENDING);

        $this->assertSame($old, $user->fresh()?->recoveryCodes());
    }

    public function test_a_user_without_two_factor_gets_no_codes(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:246
        $this->actingAs($user)->getJson('/api/user/two-factor-recovery-codes/pending')->assertNotFound();
    }
}
