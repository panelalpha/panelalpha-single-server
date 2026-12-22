<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * WordPress refuses an administrator e-mail whose domain has no dot, so the
 * install refuses it before anything is queued.
 */
final class InstallAdminEmailDomainTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function undottedDomains(): array
    {
        return [
            'a single label' => ['a@b'],
            'a host name without a dot' => ['admin@intranet'],
        ];
    }

    #[DataProvider('undottedDomains')]
    public function test_an_admin_email_whose_domain_has_no_dot_is_refused(string $email): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install)
        $this->actingAs($user)
            ->postJson('/api/projects/install', ['admin_email' => $email])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:407 (the install call's error alert)
            ->assertJsonValidationErrors('admin_email');
    }

    public function test_an_admin_email_with_a_dotted_domain_passes_the_rule(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install)
        $this->actingAs($user)
            ->postJson('/api/projects/install', ['admin_email' => 'owner@example.com'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:407 (the install call's error alert)
            ->assertJsonMissingValidationErrors('admin_email');
    }
}
