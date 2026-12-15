<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A domain of only spaces is refused like any other invalid name, although the
 * global middleware trims it to null ("no domain, pick one"); no domain at all
 * still lets the step pick.
 */
final class ServiceDomainBlankTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function blankDomainProvider(): array
    {
        return [
            'a space' => [' '],
            'spaces and a tab' => ["  \t "],
            'empty' => [''],
        ];
    }

    #[DataProvider('blankDomainProvider')]
    public function test_a_blank_domain_is_refused_before_the_engine_is_asked(string $domain): void
    {
        $this->configureEngine();
        Http::fake();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:310
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => $domain, 'name' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['domain' => 'Invalid domain name.']);

        Http::assertNothingSent();
        $this->assertSame(0, Application::query()->count());
    }

    public function test_a_named_domain_with_edge_spaces_is_not_blank(): void
    {
        $this->configureEngine();
        Http::fake();

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:310
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => ' shop.example.com ', 'source_type' => 'invalid'])
            ->assertStatus(422)
            ->assertJsonMissingValidationErrors('domain');
    }
}
