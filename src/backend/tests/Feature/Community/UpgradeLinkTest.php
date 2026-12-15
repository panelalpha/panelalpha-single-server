<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * "Upgrade Now" (`POST /api/community/upgrade/start`): the Hub's upgrade link,
 * hub-connect-contract.md §11.
 */
class UpgradeLinkTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const ORIGIN = 'http://'.TestNetwork::LOOPBACK.':9080';

    private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    protected function setUp(): void
    {
        parent::setUp();

        config(['hub.url' => self::HUB, 'app.url' => self::ORIGIN]);
        $this->configureEngine();
    }

    private function signedIn(): static
    {
        return $this->actingAs(User::factory()->create())->withHeader('Origin', self::ORIGIN);
    }

    private function guest(): static
    {
        return $this->withHeader('Origin', self::ORIGIN);
    }

    private function fakeHub(array $extra = []): void
    {
        Http::fake($extra + [
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md
            self::HUB.'/api/panel/v1/upgrade-links' => Http::response(['url' => self::HUB.'/upgrade/one-time-token'], 201),
        ]);
    }

    public function test_a_guest_gets_401(): void
    {
        User::factory()->create();

        // CA: (new in the upgrade link, no CA call site yet) no body
        $this->guest()->postJson('/api/community/upgrade/start')->assertUnauthorized();
    }

    public function test_it_is_a_404_outside_single_user_mode(): void
    {
        $this->bindMultiUserEdition([]);
        $this->fakeHub();

        $this->signedIn()->postJson('/api/community/upgrade/start')->assertNotFound();
        Http::assertNothingSent();
    }

    /**
     * A demo panel writes nothing to the Hub: the link is refused before the
     * Hub is asked, with the demo's 403, and `/home` says so up front, so the
     * Client Area offers no Upgrade there.
     */
    public function test_a_demo_panel_refuses_the_link_without_asking_the_hub(): void
    {
        config(['client-area.demo_mode' => true]);
        $this->fakeHub();
        $client = $this->signedIn();

        // CA: src/frontend/client-area/src/entities/hub/hub.api.ts:65 (new: the old navbar had no Upgrade; no body)
        $client->postJson('/api/community/upgrade/start')
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/entities/hub/use-upgrade-order.ts:49 (new: `message`, the Upgrade dialog's toast)
            ->assertExactJson(['message' => 'Not available in the demo.']);
        Http::assertNothingSent();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $client->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:134 (new: `app.edition` and `app.demo_mode`, which hide the Upgrade)
            ->assertJsonPath('app.edition', 'single-server-community')
            ->assertJsonPath('app.demo_mode', true);
    }

    public function test_the_install_gives_the_panel_an_app_id(): void
    {
        $this->assertMatchesRegularExpression(self::UUID_V4, (string) $this->app->make(PanelSettings::class)->get('app_id'));
    }

    /**
     * Keyless 2.X licensing: the Hub's install script for a licence ordered there carries the
     * licence's app_id as PANELALPHA_APP_ID; the install migration takes it, once.
     */
    public function test_the_install_takes_the_app_id_the_install_script_carries(): void
    {
        $given = '0F8D2C1E-5B7A-4C3D-9E2F-1A2B3C4D5E6F';

        $this->assertSame(strtolower($given), $this->appIdAfterInstall($given));
        $this->assertMatchesRegularExpression(self::UUID_V4, $this->appIdAfterInstall('not-a-uuid'));
        $this->assertMatchesRegularExpression(self::UUID_V4, $this->appIdAfterInstall(null));
    }

    public function test_an_installed_panel_keeps_its_app_id_whatever_the_environment_says(): void
    {
        $settings = $this->app->make(PanelSettings::class);
        $before = (string) $settings->get('app_id');

        putenv('PANELALPHA_APP_ID=0f8d2c1e-5b7a-4c3d-9e2f-1a2b3c4d5e6f');
        try {
            $this->runAppIdMigration();
        } finally {
            putenv('PANELALPHA_APP_ID');
        }

        $this->assertSame($before, (string) $this->app->make(PanelSettings::class)->get('app_id'));
    }

    private function appIdAfterInstall(?string $given): string
    {
        $this->app->make(PanelSettings::class)->forget('app_id');
        putenv($given === null ? 'PANELALPHA_APP_ID' : 'PANELALPHA_APP_ID='.$given);
        try {
            $this->runAppIdMigration();
        } finally {
            putenv('PANELALPHA_APP_ID');
        }

        return (string) $this->app->make(PanelSettings::class)->get('app_id');
    }

    private function runAppIdMigration(): void
    {
        $migration = require base_path('database/migrations/2026_11_16_100000_generate_panel_app_id.php');
        $migration->up();
    }

    public function test_start_sends_the_exact_payload_and_answers_the_hub_link(): void
    {
        $this->fakeHub();
        $appId = (string) $this->app->make(PanelSettings::class)->get('app_id');

        // CA: (new in the upgrade link, no CA call site yet) no body
        $response = $this->signedIn()->postJson('/api/community/upgrade/start')->assertOk();

        // CA reads: (new in the upgrade link, no CA call site yet) `url`, the order URL the browser opens
        $this->assertSame(['url' => self::HUB.'/upgrade/one-time-token'], $response->json());
        Http::assertSent(fn (Request $r) => $r->url() === self::HUB.'/api/panel/v1/upgrade-links'
            && $r->method() === 'POST'
            && $r->data() === [
                'app_id' => $appId,
                'product' => 'single-server-community',
                'return_url' => self::ORIGIN,
            ]);
    }

    /**
     * The Hub puts the one-time order token in the fragment, so it never reaches a server log.
     */
    public function test_the_order_url_keeps_its_fragment(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md
        $this->fakeHub([self::HUB.'/api/panel/v1/upgrade-links' => Http::response(['url' => self::HUB.'/upgrade#tok_abc123'], 201)]);

        // CA: (new in the upgrade link, no CA call site yet) no body
        $response = $this->signedIn()->postJson('/api/community/upgrade/start')->assertOk();

        // CA reads: (new in the upgrade link, no CA call site yet) `url`, the order URL the browser opens
        $this->assertSame(['url' => self::HUB.'/upgrade#tok_abc123'], $response->json());
    }

    public function test_the_app_id_is_the_same_on_every_upgrade(): void
    {
        $this->fakeHub();
        $client = $this->signedIn();

        $client->postJson('/api/community/upgrade/start')->assertOk();
        $client->postJson('/api/community/upgrade/start')->assertOk();

        $sent = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/upgrade-links'))->map(fn (array $pair) => $pair[0]['app_id']);
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0], $sent[1]);
    }

    public function test_a_panel_without_an_app_id_makes_and_keeps_one(): void
    {
        $settings = $this->app->make(PanelSettings::class);
        $settings->forget('app_id');
        $this->fakeHub();

        $this->signedIn()->postJson('/api/community/upgrade/start')->assertOk();

        $stored = (string) $settings->get('app_id');
        $this->assertMatchesRegularExpression(self::UUID_V4, $stored);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/upgrade-links') && $r['app_id'] === $stored);
    }

    /**
     * @return array<string, array{0: \Closure(): mixed, 1: int}>
     */
    public static function hubErrors(): array
    {
        return [
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md
            'not found' => [fn () => Http::response(['message' => 'Not found.'], 404), 422],
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md
            'refused' => [fn () => Http::response(['message' => 'No.'], 403), 422],
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md
            'rate limited' => [fn () => Http::response([], 429), 429],
            'unreachable' => [fn () => throw new \Illuminate\Http\Client\ConnectionException('down'), 502],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hubErrors')]
    public function test_start_maps_hub_errors(\Closure $hub, int $status): void
    {
        $this->fakeHub([self::HUB.'/api/panel/v1/upgrade-links' => $hub]);

        $response = $this->signedIn()->postJson('/api/community/upgrade/start')->assertStatus($status);

        $this->assertStringNotContainsString('"url"', (string) $response->getContent());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function foreignLinks(): array
    {
        return [
            'another host' => ['https://evil.example.net/upgrade'],
            'javascript' => ['javascript:alert(1)'],
            'a look-alike host' => [self::HUB.'.evil.test/x'],
            'no link' => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignLinks')]
    public function test_a_link_outside_the_configured_hub_is_refused(string $url): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md
        $this->fakeHub([self::HUB.'/api/panel/v1/upgrade-links' => Http::response(['url' => $url], 201)]);

        $response = $this->signedIn()->postJson('/api/community/upgrade/start')->assertStatus(502);

        $this->assertStringNotContainsString('"url"', (string) $response->getContent());
    }

    public function test_start_is_throttled(): void
    {
        $this->fakeHub();
        $client = $this->signedIn();
        for ($i = 0; $i < 5; $i++) {
            $client->postJson('/api/community/upgrade/start')->assertOk();
        }

        $client->postJson('/api/community/upgrade/start')->assertStatus(429);
    }
}
