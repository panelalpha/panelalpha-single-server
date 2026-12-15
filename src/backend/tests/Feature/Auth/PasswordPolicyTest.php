<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\PasswordValidationRules;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Tests\TestCase;

/**
 * The single panel-user password policy.
 *
 * Exercises the shared rules exactly as the reset/change actions use them –
 * via `PasswordValidationRules::passwordRules()` and `Password::defaults()`
 * (set in AppServiceProvider).
 * @see App\Actions\Fortify\PasswordValidationRules
 */
class PasswordPolicyTest extends TestCase
{
    public function test_each_policy_rule_rejects_with_a_password_error(): void
    {
        $this->assertPasswordRejected('Ab1!', 'at least 8 characters'); // min
        $this->assertPasswordRejected(str_repeat('Aa1!', 70), 'not be greater than 255 characters'); // max
        $this->assertPasswordRejected('12345678!', 'at least one letter');
        $this->assertPasswordRejected('abcdefg1!', 'at least one uppercase and one lowercase');
        $this->assertPasswordRejected('Abcdefg!', 'at least one number');
        $this->assertPasswordRejected('Abcdefg1', 'at least one symbol');
    }

    public function test_confirmation_must_match(): void
    {
        $validator = $this->validator('Valid-Password1!', 'Other-Password1!');

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('password', $validator->errors()->toArray());
    }

    public function test_a_valid_password_passes(): void
    {
        $this->assertFalse($this->validator('Valid-Password1!', 'Valid-Password1!')->fails());
    }

    public function test_the_policy_makes_no_http_request_when_uncompromised_is_off(): void
    {
        Http::fake();

        $this->assertFalse(config('auth.password_uncompromised'));
        $this->assertFalse($this->validator('Valid-Password1!', 'Valid-Password1!')->fails());

        // `uncompromised()` would call the external HIBP API; it must stay off.
        Http::assertNothingSent();
    }

    /**
     * bcrypt throws on a NUL byte, so the bare policy refuses it itself: the sign-up, the invitation, the set-password
     * step of the login and the Admin Area forms answer a 422 on the password.
     */
    public function test_the_bare_policy_refuses_a_nul_byte(): void
    {
        $validator = Validator::make(['password' => "Str0ng!Pass\0w0rd"], ['password' => [Password::defaults()]]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('password', $validator->errors()->toArray());
        $this->assertFalse(Validator::make(['password' => 'Str0ng!Passw0rd'], ['password' => [Password::defaults()]])->fails());
    }

    /**
     * bcrypt reads only the first 72 bytes, so a longer password would sign in with its first 72 bytes alone. The
     * limit counts bytes: a letter with an accent takes two.
     */
    public function test_a_password_over_72_bytes_is_refused(): void
    {
        $this->assertFalse($this->validator(str_repeat('Aa1!', 18), str_repeat('Aa1!', 18))->fails());
        $this->assertPasswordRejected(str_repeat('Aa1!', 18).'b', 'must not be longer than 72 bytes');
        $this->assertPasswordRejected('Aa1!'.str_repeat('ż', 35), 'must not be longer than 72 bytes');
        $this->assertTrue(Validator::make(['password' => str_repeat('Aa1!', 25)], ['password' => [Password::defaults()]])->fails());
    }

    private function validator(string $password, string $confirmation): ValidatorContract
    {
        // The real trait, not a copy of its rules.
        $rules = new class
        {
            use PasswordValidationRules;

            /**
             * @return array<int, mixed>
             */
            public function rules(): array
            {
                return $this->passwordRules();
            }
        };

        return Validator::make(
            ['password' => $password, 'password_confirmation' => $confirmation],
            ['password' => $rules->rules()],
        );
    }

    private function assertPasswordRejected(string $password, string $message): void
    {
        $validator = $this->validator($password, $password);

        $this->assertTrue($validator->fails(), "Expected [$password] to be rejected.");
        $this->assertStringContainsString($message, implode(' ', $validator->errors()->get('password')));
    }
}
