<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * An international top-level domain in punycode (`xn--p1ai`) is a valid name
 * wherever a domain is added; the server decides whether it takes it.
 */
final class PunycodeTopLevelDomainTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string DOMAIN = 'example.xn--p1ai';

    public function test_a_domain_under_a_punycode_top_level_domain_is_added_to_a_project(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:297 -> store
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['type' => 'addon', 'domain' => self::DOMAIN])
            ->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['domain'] === self::DOMAIN);
    }

    public function test_the_domain_step_creates_a_project_on_it(): void
    {
        // The job that follows the create would poll it.
        Queue::fake();
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll; :300 -> storeAsync
        Http::fake([
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'shop']], 202),
        ]);

        $this->actingAs(User::factory()->create())
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['source_type' => 'files', 'domain' => self::DOMAIN])
            ->assertStatus(202);

        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects') && $request['domain'] === self::DOMAIN);
    }

    #[DataProvider('names')]
    public function test_the_domain_grammar(string $name, bool $valid): void
    {
        $this->assertSame($valid ? 1 : 0, preg_match(DomainValidation::NAME, $name));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function names(): array
    {
        return [
            'punycode' => [self::DOMAIN, true],
            'upper case' => ['xn--e1afmkfd.XN--P1AI', true],
            'the longest punycode label' => ['a.xn--'.str_repeat('a', 59), true],
            'a label over 63 characters' => ['a.xn--'.str_repeat('a', 60), false],
            'nothing after the prefix' => ['a.xn--', false],
            'a hyphen at the end' => ['a.xn--p1ai-', false],
            'digits without the prefix' => ['a.c0m', false],
            'an address' => [TestNetwork::public(10), false],
        ];
    }
}
