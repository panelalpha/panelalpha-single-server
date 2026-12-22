<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `PUT /api/user/edit` refuses a name or company name with a NUL byte or a
 * right-to-left override, which would show blank or reversed.
 */
class ProfileNameUnshowableTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'NUL byte in the last name' => ['last_name', "Love\0lace"],
            'right-to-left override in the first name' => ['first_name', "Ada\u{202E}nimda"],
            'right-to-left override in the company name' => ['company_name', "Acme\u{202E}moc"],
        ];
    }

    #[DataProvider('names')]
    public function test_a_name_with_control_or_direction_characters_is_refused(string $field, string $value): void
    {
        $user = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)
            ->putJson('/api/user/edit', ['first_name' => 'Ada', 'last_name' => 'Lovelace', $field => $value])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:566 (the refusal's `message`)
            ->assertJsonPath('message', 'The '.str_replace('_', ' ', $field).' cannot contain control, text-direction or invisible characters.');

        $user->refresh();
        $this->assertSame('Ada', $user->first_name);
        $this->assertSame('Lovelace', $user->last_name);
    }

    public function test_a_stored_name_sent_back_unchanged_still_saves_the_profile(): void
    {
        $user = User::factory()->create(['first_name' => 'Ada', 'last_name' => "Love\u{202E}lace"]);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)
            ->putJson('/api/user/edit', ['first_name' => 'Ada', 'last_name' => "Love\u{202E}lace", 'company_name' => 'Example'])
            ->assertOk();

        $this->assertSame('Example', $user->refresh()->company_name);
    }
}
