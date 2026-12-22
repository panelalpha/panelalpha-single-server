<?php

namespace Tests\Feature\ClientArea\Import;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Projects\WordPressImportService;
use PanelAlpha\ClientArea\Support\IdnUrl;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A source on an internationalised domain is imported as a browser opens it:
 * every step works on the punycode host, which is the only form DNS, the
 * host guard, the project's domain and the Engine take.
 */
final class ImportIdnSourceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string SITE = 'https://bücher.de/';

    private const string ASCII_SITE = 'https://xn--bcher-kva.de/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        // Real DNS knows the punycode name only.
        $this->fakeHostResolver([
            'bücher.de' => [],
            'xn--bcher-kva.de' => [TestNetwork::public(20)],
        ]);
    }

    public function test_the_url_step_reaches_an_idn_site(): void
    {
        Http::fake([
            // External: the old site's own front page
            'https://xn--bcher-kva.de*' => Http::response('<script src="/wp-includes/js/jquery.js"></script>'),
            // Engine: core/app/Http/Requests/WordpressMigrationStoreRequest.php:72 -> url rule (an unresolvable host, 422)
            'engine.example.com/api/wordpress/migrations/test' => Http::response(['message' => 'Source WordPress host did not resolve', 'errors' => ['url' => ['Source WordPress host did not resolve']]], 422),
        ]);

        $this->actingAs(User::factory()->create())
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:314
            ->getJson('/api/projects/import/test-wordpress-url?'.http_build_query(['url' => self::SITE]))
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingImportUrlModal.vue:250
            ->assertExactJson(['wordpress_detected' => true, 'error_message' => null]);
    }

    public function test_the_connection_test_sends_the_engine_the_punycode_addresses(): void
    {
        // Engine: core/app/System/Project/PhpHosting/WordPress/Migration/SourceProbe.php:53 -> run (`ok`, the site's home and login page)
        Http::fake(['engine.example.com/api/wordpress/migrations/test' => Http::response([
            'ok' => true,
            'url' => 'https://xn--bcher-kva.de',
            'login_url' => 'https://xn--bcher-kva.de/wp-login.php',
            'rest_mode' => 'wp_json',
            'wordpress_version' => '6.8.1',
            'domain' => 'xn--bcher-kva.de',
        ])]);

        $this->actingAs(User::factory()->create())
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:343
            ->postJson('/api/projects/import/test-wordpress-connection', $this->connectionBody())
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingImportSimpleMethodModal.vue:274
            ->assertJsonPath('success', true);

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'wordpress/migrations/test')
            && $r['url'] === self::ASCII_SITE
            && ($r['login_url'] ?? null) === self::ASCII_SITE.'wp-login.php');
    }

    public function test_the_domain_step_creates_the_project_on_the_punycode_domain(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'xnbcherkva', 'details' => ['username' => 'xnbcherkva', 'domain' => 'xn--bcher-kva.de']]], 202),
        ]);

        $id = $this->actingAs(User::factory()->create())
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:355
            ->postJson('/api/projects/import/domain', ['service_id' => VirtualService::ID, 'url' => self::SITE])
            ->assertOk()
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:466
            ->assertJsonPath('data.domain', 'xn--bcher-kva.de')
            ->json('data.id');

        $this->assertDatabaseHas(Application::class, ['id' => $id, 'domain' => 'xn--bcher-kva.de']);
    }

    public function test_the_import_records_the_punycode_source(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->domainStepProject($user, 'xnbcherkva', ['domain' => 'xn--bcher-kva.de']);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:375
            ->postJson('/api/projects/import/import', $this->connectionBody(['domain_id' => $application->id, 'shared_access' => []]))
            ->assertCreated();

        $import = WordPressImport::query()->where('application_id', $application->id)->firstOrFail();
        $this->assertSame(self::ASCII_SITE, $import->source_url);
        $this->assertSame(self::ASCII_SITE, $import->source['url'] ?? null);
        $this->assertSame(self::ASCII_SITE.'wp-login.php', $import->source['login_url'] ?? null);
    }

    public function test_the_bulk_import_source_goes_to_the_engine_as_punycode(): void
    {
        $source = app(WordPressImportService::class)->adminSource('https://bücher.de', 'admin', 'Secret-pass-1');

        $this->assertSame('https://xn--bcher-kva.de', $source['url']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function addresses(): array
    {
        return [
            'an ASCII address is kept as it is' => ['https://www.Blog.example.org/a?b=c', 'https://www.Blog.example.org/a?b=c'],
            'port, path, query and fragment are kept' => ['https://bücher.de:8443/bücher.de?q=bücher.de#x', 'https://xn--bcher-kva.de:8443/bücher.de?q=bücher.de#x'],
            'the host after a userinfo' => ['https://bücher.de@bücher.de/', 'https://bücher.de@xn--bcher-kva.de/'],
            'capitals fold as in a browser' => ['http://BÜCHER.de', 'http://xn--bcher-kva.de'],
            'ß is kept, as browsers resolve it' => ['https://fuß.de/', 'https://xn--fu-hia.de/'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_only_the_host_is_converted(string $url, string $expected): void
    {
        $this->assertSame($expected, IdnUrl::toAscii($url));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function connectionBody(array $overrides = []): array
    {
        // CA: src/frontend/client-area/src/views/onboarding/import-simple.ts:70-78
        return $overrides + [
            'type' => 'plugin',
            'service_id' => VirtualService::ID,
            'url' => self::SITE,
            'login_url' => self::SITE.'wp-login.php',
            'username' => 'admin',
            'password' => 'Secret-pass-1',
            'using_admin_login_credentials' => true,
        ];
    }
}
