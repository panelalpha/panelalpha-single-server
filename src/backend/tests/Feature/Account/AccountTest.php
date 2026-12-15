<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The account routes: /user/edit, /user/edit/email, /user/language, /user/dark-mode.
 * @see packages/api/routes/api.php:717-723 (old account routes)
 * @see packages/client-area/src/apis/Auth.js:273 (logout), views/Login.vue:548 (hub_login)
 */
class AccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_updates_profile(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:613 (the old body's `success` key the CA expects)
        $this->actingAs($user)
            ->putJson('/api/user/edit', [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'company_name' => 'Example',
                'language' => 'en',
                'new_device_detection' => 'ip, device',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $user->refresh();
        $this->assertSame('Ada', $user->first_name);
        $this->assertSame('Lovelace', $user->last_name);
        $this->assertSame('Example', $user->company_name);
        $this->assertSame('ip, device', $user->new_device_detection);
    }

    /**
     * The old endpoint's limit (`MyAccountController::update()`,
     * app/Http/Controllers/User/MyAccountController.php:27-31: `String|max:255`).
     * The form asks for at most 20 characters (`NAME_MAX_LENGTH`), as the old
     * one did; the endpoint is not stricter than the old panel, so a name it
     * wrote (a 26-character e-mail address for a wizard first user)
     * can still be saved.
     *
     * @return array<string, array{int}>
     */
    public static function namesLongerThanTheOldMaximum(): array
    {
        return [
            '256 characters' => [256],
            '300 characters' => [300],
        ];
    }

    #[DataProvider('namesLongerThanTheOldMaximum')]
    public function test_refuses_a_name_longer_than_the_old_maximum(int $length): void
    {
        $user = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA's name rules and error text)
        $this->actingAs($user)
            ->putJson('/api/user/edit', [
                'first_name' => str_repeat('a', $length),
                'last_name' => 'Lovelace',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['first_name']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA's name rules and error text)
        $this->actingAs($user)
            ->putJson('/api/user/edit', [
                'first_name' => 'Ada',
                'last_name' => str_repeat('b', $length),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['last_name']);

        $user->refresh();
        $this->assertSame('Ada', $user->first_name);
        $this->assertSame('Lovelace', $user->last_name);
    }

    /**
     * 1.x parity: the old endpoint took each name as optional (`String|max:255`,
     * no `required`), so a profile without a name – an imported or API-made user
     * – saves. The Client Area form still asks for both, as the old one did.
     */
    public function test_accepts_a_profile_without_names(): void
    {
        $user = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        // CA reads: src/frontend/client-area/src/views/account/profile/account.api.ts:46 (the CA's name rules)
        $this->actingAs($user)
            ->putJson('/api/user/edit', ['first_name' => '', 'last_name' => '', 'company_name' => 'Example'])
            ->assertOk();

        $user->refresh();
        $this->assertNull($user->first_name);
        $this->assertNull($user->last_name);
        $this->assertSame('Example', $user->company_name);
    }

    /**
     * The full name (`/home` user.name, which the Client Area shows) follows the first and last name, as the old
     * panel's derived name did.
     */
    public function test_the_full_name_follows_a_change_of_the_first_or_last_name(): void
    {
        $user = User::factory()->create(['name' => 'Fresh Seven QA', 'first_name' => 'Fresh', 'last_name' => 'Seven QA']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)->putJson('/api/user/edit', ['first_name' => 'Ada', 'last_name' => 'Seven QA'])->assertOk();
        $this->assertSame('Ada Seven QA', $user->refresh()->name);

        // A first name of spaces is cleared (TrimStrings): the full name is the last name alone.
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)->putJson('/api/user/edit', ['first_name' => '   ', 'last_name' => 'Seven QA'])->assertOk();
        $user->refresh();
        $this->assertNull($user->first_name);
        $this->assertSame('Seven QA', $user->name);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/boot-prefetch.ts:21 (the CA boots the store from the /home payload)
            ->assertJsonPath('user.name', 'Seven QA');

        // No first or last name: the company, as the old derived name.
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)->putJson('/api/user/edit', ['first_name' => '', 'last_name' => '', 'company_name' => 'Example'])->assertOk();
        $this->assertSame('Example', $user->refresh()->name);
    }

    /**
     * With every name cleared the full name falls back to the e-mail's local part, as for a user created without a name.
     */
    public function test_clearing_every_name_falls_back_to_the_email_local_part(): void
    {
        $user = User::factory()->create(['name' => 'Zed Old', 'first_name' => 'Zed', 'last_name' => 'Old', 'company_name' => null, 'email' => 'zed.user@example.com']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)->putJson('/api/user/edit', ['first_name' => '', 'last_name' => '', 'company_name' => ''])->assertOk();
        $this->assertSame('zed.user', $user->refresh()->name);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:260
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.store.ts:45 (the CA boots the store from the /home payload)
            ->assertJsonPath('user.name', 'zed.user');
    }

    /**
     * A stored name longer than the form's 20 characters (the wizard
     * wrote a 26-character e-mail address into `first_name`) must not block the
     * rest of the profile.
     */
    public function test_saves_a_long_stored_name_and_other_fields(): void
    {
        $user = User::factory()->create(['first_name' => 'admin@test-120.example.com', 'last_name' => '']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)
            ->putJson('/api/user/edit', [
                'first_name' => 'admin@test-120.example.com',
                'last_name' => '',
                'company_name' => 'Example',
                'language' => 'en',
            ])
            ->assertOk();

        $user->refresh();
        $this->assertSame('admin@test-120.example.com', $user->first_name);
        $this->assertSame('Example', $user->company_name);
    }

    public function test_rejects_an_unknown_device_detection_or_language(): void
    {
        $user = User::factory()->create();

        // Old enum values only.
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA surfaces `error.response.data.message`)
        $this->actingAs($user)
            ->putJson('/api/user/edit', ['new_device_detection' => 'always'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_device_detection']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA surfaces `error.response.data.message`)
        $this->actingAs($user)
            ->putJson('/api/user/edit', ['language' => 'klingon'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['language']);
    }

    public function test_email_is_stored_lower_cased(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com', 'password' => 'password123']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        $this->actingAs($user)
            ->putJson('/api/user/edit/email', ['email' => 'New@Example.com', 'password' => 'password123'])
            ->assertOk();

        $this->assertSame('new@example.com', $user->fresh()->email);
    }

    public function test_email_uniqueness_is_case_insensitive(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $user = User::factory()->create(['email' => 'mine@example.com', 'password' => 'password123']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA shows `errors.email[0]`)
        $this->actingAs($user)
            ->putJson('/api/user/edit/email', ['email' => 'TAKEN@example.com', 'password' => 'password123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_accepts_the_address_the_account_already_has(): void
    {
        $user = User::factory()->create(['email' => 'mine@example.com', 'password' => 'password123']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:613 (the old body's `success` key)
        $this->actingAs($user)
            ->putJson('/api/user/edit/email', ['email' => 'mine@example.com', 'password' => 'password123'])
            ->assertOk()
            ->assertJson(['success' => true]);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        $this->actingAs($user)
            ->putJson('/api/user/edit/email', ['email' => 'MINE@example.com', 'password' => 'password123'])
            ->assertOk();

        $this->assertSame('mine@example.com', $user->fresh()->email);
    }

    public function test_the_email_change_password_check_is_throttled(): void
    {
        $user = User::factory()->create(['email' => 'mine@example.com', 'password' => 'password123']);

        // Six wrong guesses a minute (as POST /user/confirm-password); the
        // seventh is refused before the password is checked.
        for ($i = 0; $i < 6; $i++) {
            // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
            $this->actingAs($user)
                ->putJson('/api/user/edit/email', ['email' => 'new'.$i.'@example.com', 'password' => 'wrong-'.$i])
                ->assertStatus(422);
        }

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        $this->actingAs($user)
            ->putJson('/api/user/edit/email', ['email' => 'new@example.com', 'password' => 'password123'])
            ->assertStatus(429);

        $this->assertSame('mine@example.com', $user->fresh()->email);
    }

    public function test_updates_email_after_password_confirmation(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com', 'password' => 'password123']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:613 (the old body's `success` key)
        $this->actingAs($user)
            ->putJson('/api/user/edit/email', ['email' => 'new@example.com', 'password' => 'password123'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame('new@example.com', $user->fresh()->email);
    }

    public function test_rejects_email_change_with_wrong_password(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com', 'password' => 'password123']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:56
        // CA reads: src/frontend/client-area/src/views/account/profile/DevicesTable.vue:336 (the CA surfaces `error.response.data.message`)
        $this->actingAs($user)
            ->putJson('/api/user/edit/email', ['email' => 'new@example.com', 'password' => 'wrong-password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertSame('old@example.com', $user->fresh()->email);
    }

    public function test_sets_language_and_dark_mode(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:425
        $this->actingAs($user)
            ->putJson('/api/user/language', ['language' => 'en'])
            ->assertOk();
        $this->assertSame('en', $user->fresh()->language);

        // CA: src/frontend/client-area/src/app/shell/shell.api.ts:5
        $this->actingAs($user)
            ->putJson('/api/user/dark-mode', ['dark_mode' => true])
            ->assertOk();
        $this->assertTrue($user->fresh()->dark_mode);
    }

    public function test_account_endpoints_require_authentication(): void
    {
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->putJson('/api/user/edit', ['first_name' => 'Ada'])->assertUnauthorized();
        // CA: src/frontend/client-area/src/app/shell/shell.api.ts:5
        $this->putJson('/api/user/dark-mode', ['dark_mode' => true])->assertUnauthorized();
    }
}
