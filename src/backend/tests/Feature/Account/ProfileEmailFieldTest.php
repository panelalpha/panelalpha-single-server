<?php

namespace Tests\Feature\Account;

use App\Http\Requests\Account\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The address changes only through `PUT /api/user/edit/email`, with the
 * password; the profile body refuses another one and takes the client's own
 * address sent back unchanged.
 */
final class ProfileEmailFieldTest extends TestCase
{
    use RefreshDatabase;

    public function test_another_address_in_the_profile_body_is_refused_and_the_own_one_passes(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $refused = Validator::make(['first_name' => 'Ada', 'email' => 'other@example.com'], self::rules($user));
        $this->assertTrue($refused->fails());
        $this->assertArrayHasKey('email', $refused->errors()->toArray());

        $this->assertFalse(Validator::make(['first_name' => 'Ada', 'email' => 'ada@example.com'], self::rules($user))->fails());
        $this->assertFalse(Validator::make(['first_name' => 'Ada'], self::rules($user))->fails());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function blankAddresses(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'spaces only' => ['   '],
        ];
    }

    #[DataProvider('blankAddresses')]
    public function test_a_blank_address_in_the_profile_body_is_refused_and_the_stored_one_kept(mixed $email): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)
            ->putJson('/api/user/edit', ['first_name' => 'Ada', 'email' => $email])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:569 (the refusal's `message`)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame('ada@example.com', $user->refresh()->email);
    }

    /**
     * @return array<string, mixed>
     */
    private static function rules(User $user): array
    {
        $request = new ProfileUpdateRequest;
        $request->setUserResolver(static fn (): User => $user);

        return $request->rules();
    }
}
