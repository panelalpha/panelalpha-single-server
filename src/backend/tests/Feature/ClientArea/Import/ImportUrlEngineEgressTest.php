<?php

namespace Tests\Feature\ClientArea\Import;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\HostGuard;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The import's address step follows the Engine's egress policy: the import
 * runs from the Engine, so a source the panel's guard refuses but the Engine
 * may reach (a LAN source on an Engine with private egress allowed) passes as
 * "not detected", which the Client Area lets the user continue past. The
 * Engine is asked without the wp-admin login, so it only validates the
 * address and never contacts the site.
 */
final class ImportUrlEngineEgressTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string LAN_SITE = 'https://wp.lan.example';

    private const string PUBLIC_SITE = 'https://www.blog.example.org';

    /** The Engine's refusal of a source address (`SourceFetchGuard::REFUSED`). */
    private const string ENGINE_REFUSAL = 'Source WordPress URL must lead to a public address: loopback, link-local, private, reserved, Docker network and this Engine\'s own addresses are refused.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        $this->fakeHostResolver([
            'wp.lan.example' => [TestNetwork::private(25)],
            'www.blog.example.org' => [TestNetwork::public(20)],
        ]);
    }

    /**
     * The Engine's 422 for a test body without the login: only the missing
     * fields, when the address passed.
     *
     * @return array<string, mixed>
     */
    private static function loginMissing(): array
    {
        return [
            'message' => 'The username field is required. (and 1 more error)',
            'errors' => ['username' => ['The username field is required.'], 'password' => ['The password field is required.']],
        ];
    }

    public function test_a_private_source_the_engine_may_reach_passes_the_address_step(): void
    {
        // Engine: core/app/Http/Requests/WordpressMigrationStoreRequest.php:72 -> source_ip / url rule (SourceFetchGuard refusal, 422)
        Http::fake(['engine.example.com/api/wordpress/migrations/test' => Http::response(self::loginMissing(), 422)]);

        $this->actingAs(User::factory()->create())
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->getJson('/api/projects/import/test-wordpress-url?'.http_build_query(['url' => self::LAN_SITE]))
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->assertExactJson(['wordpress_detected' => false, 'error_message' => null]);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'wordpress/migrations/test')
            && $request['url'] === self::LAN_SITE
            && ! isset($request['username'], $request['password'], $request['source_ip']));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'wp.lan.example'));
    }

    public function test_a_pinned_private_address_the_engine_may_reach_passes_the_address_step(): void
    {
        // Engine: core/app/Http/Requests/WordpressMigrationStoreRequest.php:72 -> source_ip / url rule (SourceFetchGuard refusal, 422)
        Http::fake(['engine.example.com/api/wordpress/migrations/test' => Http::response(self::loginMissing(), 422)]);

        $this->actingAs(User::factory()->create())
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->getJson('/api/projects/import/test-wordpress-url?'.http_build_query(['url' => self::PUBLIC_SITE, 'ip_address' => TestNetwork::PRIVATE_10]))
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->assertExactJson(['wordpress_detected' => false, 'error_message' => null]);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'wordpress/migrations/test')
            && $request['source_ip'] === TestNetwork::PRIVATE_10);
    }

    public function test_a_redirect_to_a_private_source_the_engine_may_reach_passes_the_address_step(): void
    {
        Http::fake([
            // Engine: core/app/Http/Requests/WordpressMigrationStoreRequest.php:72 -> source_ip / url rule (SourceFetchGuard refusal, 422)
            'engine.example.com/api/wordpress/migrations/test' => Http::response(self::loginMissing(), 422),
            // External: the public address sends the visitor to the LAN site
            'https://www.blog.example.org*' => Http::response('', 302, ['Location' => self::LAN_SITE.'/']),
        ]);

        $this->actingAs(User::factory()->create())
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->getJson('/api/projects/import/test-wordpress-url?'.http_build_query(['url' => self::PUBLIC_SITE]))
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->assertExactJson(['wordpress_detected' => false, 'error_message' => null]);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'wordpress/migrations/test')
            && $request['url'] === self::LAN_SITE.'/');
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function refusedByBoth(): array
    {
        return [
            'a name on a private address' => [['url' => self::LAN_SITE], 'url'],
            'a pinned private address' => [['url' => self::PUBLIC_SITE, 'ip_address' => TestNetwork::PRIVATE_10], 'source_ip'],
        ];
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('refusedByBoth')]
    public function test_an_address_the_engine_refuses_too_keeps_the_refusal(array $query, string $engineField): void
    {
        // Engine: core/app/Http/Requests/WordpressMigrationStoreRequest.php:72 -> source_ip / url rule (SourceFetchGuard refusal, 422)
        Http::fake(['engine.example.com/api/wordpress/migrations/test' => Http::response([
            'message' => self::ENGINE_REFUSAL,
            'errors' => [$engineField => [self::ENGINE_REFUSAL]] + self::loginMissing()['errors'],
        ], 422)]);

        $this->actingAs(User::factory()->create())
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->getJson('/api/projects/import/test-wordpress-url?'.http_build_query($query))
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->assertExactJson(['wordpress_detected' => false, 'error_message' => HostGuard::REFUSAL]);
    }

    public function test_an_engine_that_does_not_answer_keeps_the_refusal(): void
    {
        // Engine: core/app/Http/Requests/WordpressMigrationStoreRequest.php:72 -> source_ip / url rule (no answer)
        Http::fake(['engine.example.com/api/wordpress/migrations/test' => Http::failedConnection()]);

        $this->actingAs(User::factory()->create())
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->getJson('/api/projects/import/test-wordpress-url?'.http_build_query(['url' => self::LAN_SITE]))
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:315
            ->assertExactJson(['wordpress_detected' => false, 'error_message' => HostGuard::REFUSAL]);
    }

    public function test_the_service_the_site_is_imported_into_may_be_named(): void
    {
        // Engine: core/app/Http/Requests/WordpressMigrationStoreRequest.php:72 -> source_ip / url rule (SourceFetchGuard refusal, 422)
        Http::fake(['engine.example.com/api/wordpress/migrations/test' => Http::response(self::loginMissing(), 422)]);
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:317
        $this->getJson('/api/projects/import/test-wordpress-url?'.http_build_query(['url' => self::LAN_SITE, 'service_id' => VirtualService::ID]))
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:317
            ->assertExactJson(['wordpress_detected' => false, 'error_message' => null]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:317
        $this->getJson('/api/projects/import/test-wordpress-url?'.http_build_query(['url' => self::LAN_SITE, 'service_id' => VirtualService::ID + 1]))
            ->assertNotFound();
        Http::assertSentCount(1);
    }
}
