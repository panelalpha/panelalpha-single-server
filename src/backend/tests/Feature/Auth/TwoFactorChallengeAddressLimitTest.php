<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The two-factor challenge counts wrong codes per account and address: whoever
 * knows the password cannot lock the owner out from another address, while
 * the account's total over all addresses stays bounded.
 */
final class TwoFactorChallengeAddressLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_wrong_codes_from_one_address_do_not_lock_the_owner_out_at_another(): void
    {
        $user = $this->userWithConfirmedTwoFactor();

        $this->signIn(TestNetwork::DOCUMENTATION_1);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->challenge(TestNetwork::DOCUMENTATION_1, '000000')->assertStatus(422);
        }
        $this->challenge(TestNetwork::DOCUMENTATION_1, '000000')->assertStatus(429);

        // The owner, in another browser at another address, with the right code.
        $this->flushSession();
        $this->signIn(TestNetwork::DOCUMENTATION_2);
        $this->challenge(TestNetwork::DOCUMENTATION_2, $this->currentCode($user))->assertNoContent();
        $this->assertAuthenticatedAs($user->fresh());
    }

    public function test_a_new_sign_in_from_the_same_address_keeps_its_count(): void
    {
        $user = $this->userWithConfirmedTwoFactor();

        $this->signIn(TestNetwork::DOCUMENTATION_1);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->challenge(TestNetwork::DOCUMENTATION_1, '000000')->assertStatus(422);
        }

        $this->flushSession();
        $this->signIn(TestNetwork::DOCUMENTATION_1);
        $this->challenge(TestNetwork::DOCUMENTATION_1, $this->currentCode($user))->assertStatus(429);
        $this->assertGuest();
    }

    public function test_the_accounts_total_over_all_addresses_stays_bounded(): void
    {
        $user = $this->userWithConfirmedTwoFactor();

        // Three addresses, five wrong codes each: every one is checked.
        foreach ([TestNetwork::DOCUMENTATION_1, TestNetwork::DOCUMENTATION_2, TestNetwork::DOCUMENTATION_3] as $address) {
            $this->flushSession();
            $this->signIn($address);
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $this->challenge($address, '000000')->assertStatus(422);
            }
        }

        // The account has had fifteen this minute: a fourth address is refused too.
        $this->flushSession();
        $this->signIn(TestNetwork::public(9));
        $this->challenge(TestNetwork::public(9), $this->currentCode($user))->assertStatus(429);
        $this->assertGuest();
    }

    private function signIn(string $address): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:225 (two_factor)
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'password123'])
            ->assertOk()
            ->assertJson(['two_factor' => true]);
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function challenge(string $address, string $code): TestResponse
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:233
        return $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/two-factor-challenge', ['code' => $code]);
    }

    private function currentCode(User $user): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt((string) $user->two_factor_secret));
    }

    private function userWithConfirmedTwoFactor(): User
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => 'password123',
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
        ]);
        // Recovery codes must be present for a challenge to be offered.
        app(GenerateNewRecoveryCodes::class)($user);

        return $user->fresh() ?? $user;
    }
}
