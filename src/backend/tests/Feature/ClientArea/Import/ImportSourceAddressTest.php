<?php

namespace Tests\Feature\ClientArea\Import;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\StartWordPressImportJob;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The WordPress import's source address is the Engine's rule: an address the
 * panel would not contact itself is put to the Engine's test before the
 * answer, so a LAN source imports where the Engine allows private egress.
 */
final class ImportSourceAddressTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** The Engine's refusal of a source address (`SourceFetchGuard::REFUSED`). */
    private const string ENGINE_REFUSAL = 'Source WordPress URL must lead to a public address: loopback, link-local, private, reserved, Docker network and this Engine\'s own addresses are refused.';

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function sources(): array
    {
        return [
            'a name on a private address' => [['url' => 'https://wp.private.example']],
            'loopback' => [['url' => 'http://localhost/']],
            'link-local metadata' => [['url' => 'http://'.TestNetwork::METADATA.'/latest/meta-data/']],
            'the Engine itself' => [['url' => 'https://engine.example.com:2011/api']],
            'a pinned private address' => [['url' => 'https://www.blog.example.org', 'ip_address' => TestNetwork::PRIVATE_10]],
        ];
    }

    /**
     * @param  array<string, string>  $source
     */
    #[DataProvider('sources')]
    public function test_import_and_its_connection_test_answer_the_engines_refusal_of_a_source_address(array $source): void
    {
        Queue::fake();
        $this->fakeHostResolver([
            'wp.private.example' => [TestNetwork::private(25)],
            'localhost' => [TestNetwork::LOOPBACK],
            'www.blog.example.org' => [TestNetwork::public(20)],
        ]);
        $engineField = isset($source['ip_address']) ? 'source_ip' : 'url';
        // Engine: core/app/Http/Requests/WordpressMigrationStoreRequest.php:72 -> source_ip / url rule (SourceFetchGuard refusal, 422)
        Http::fake(['engine.example.com/api/wordpress/migrations/test' => Http::response(['message' => self::ENGINE_REFUSAL, 'errors' => [$engineField => [self::ENGINE_REFUSAL]]], 422)]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'blogexampl', ['domain' => 'blog.example.org']);
        $body = $source + self::credentials();
        $field = isset($source['ip_address']) ? 'ip_address' : 'url';

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:344
            ->postJson('/api/projects/import/test-wordpress-connection', $body)
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingImportAdvancedMethodModal.vue:471 (the request's error)
            ->assertJsonPath("errors.{$field}.0", self::ENGINE_REFUSAL);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:376
            ->postJson('/api/projects/import/import', $body + ['domain_id' => $application->id, 'shared_access' => []])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonPath("errors.{$field}.0", self::ENGINE_REFUSAL);

        $this->assertSame(0, WordPressImport::query()->count());
        Queue::assertNotPushed(StartWordPressImportJob::class);
    }

    public function test_a_private_source_the_engine_allows_is_tested_and_imported(): void
    {
        Queue::fake();
        // An Engine with private egress allowed tries the LAN address.
        // Engine: core/app/System/Project/PhpHosting/WordPress/Migration/SourceProbe.php:68 -> run (a failed source is a 200 `{ok:false, error_type, message}`)
        Http::fake(['engine.example.com/api/wordpress/migrations/test' => Http::response(['ok' => false, 'error_type' => 'unreachable', 'message' => 'Source WordPress HTTP request failed.'])]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'blogexampl', ['domain' => 'blog.example.org']);
        $body = ['url' => 'https://www.blog.example.org', 'ip_address' => TestNetwork::PRIVATE_10] + self::credentials();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:344
            ->postJson('/api/projects/import/test-wordpress-connection', $body)
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/import-connection.ts:22 (no `success`: the test failed)
            ->assertJsonPath('success', false);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:376
            ->postJson('/api/projects/import/import', $body + ['domain_id' => $application->id, 'shared_access' => []])
            ->assertCreated();

        $this->assertSame(1, WordPressImport::query()->count());
        Queue::assertPushed(StartWordPressImportJob::class);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), 'wordpress/migrations/test')
            && $request['source_ip'] === TestNetwork::PRIVATE_10);
    }

    /**
     * @return array<string, mixed>
     */
    private static function credentials(): array
    {
        return [
            'type' => 'plugin',
            'service_id' => VirtualService::ID,
            'username' => 'admin',
            'password' => 'Secret-pass-1',
            'using_admin_login_credentials' => true,
        ];
    }
}
