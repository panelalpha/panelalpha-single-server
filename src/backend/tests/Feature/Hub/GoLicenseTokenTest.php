<?php

namespace Tests\Feature\Hub;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use PanelAlpha\Hub\Contracts\HubPanel;
use PanelAlpha\Hub\Contracts\HubSettings;
use PanelAlpha\Hub\Go\GoNotConnected;
use PanelAlpha\Hub\Go\GoToken;
use PanelAlpha\Hub\Go\GoUnavailable;
use PanelAlpha\Hub\HubPairing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Packages\Hub\StubHubPanel;

/**
 * PanelAlpha Go without a Hub pairing on a Hub without `go-token` (its 404,
 * hub-connect-contract.md §10, "Legacy"): a panel with a licence key (the paid
 * editions; here a stub `HubPanel`, Community has none) then asks the Hub's
 * unsigned `license-credential` for the Go token. A 403 is "not connected" and
 * remembered for ten minutes; a 429, a 503 or no answer is "try later"; the
 * pairing is never touched. The `go-token` path itself is `GoTokenAppIdTest`.
 */
final class GoLicenseTokenTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const GO = 'https://go.test';

    private const LICENSE = 'PA-LICENSE-0123456789';

    private const LICENSE_CREDENTIAL = self::HUB.'/api/panel/v1/license-credential';

    private const CREDENTIAL = self::HUB.'/api/panel/v1/credential';

    private const GO_TOKEN = self::HUB.'/api/panel/v1/go-token';

    private const APP_ID = '0f8fad5b-d9cb-469f-a165-70867728950e';

    private StubHubPanel $panel;

    protected function setUp(): void
    {
        parent::setUp();

        config(['hub.url' => self::HUB, 'hub.go_url' => self::GO]);
        Cache::flush();
        $this->panel = new StubHubPanel(product: HubPanel::SINGLE_SERVER, licenseKey: self::LICENSE, appId: self::APP_ID);
        $this->app->instance(HubPanel::class, $this->panel);
        // A Hub without `go-token` (404): the licence key's legacy `/license-credential`, which these tests cover.
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::GO_TOKEN => Http::response(['message' => 'Not Found'], 404)]);
    }

    /**
     * A PanelAlpha Hub credential answer (hub-connect-contract §10).
     *
     * @return array{token: string, expires_at: string}
     */
    private function credential(string $token, int $seconds = 3600): array
    {
        return ['token' => $token, 'expires_at' => now()->addSeconds($seconds)->toIso8601String()];
    }

    private function licenseCacheKey(): string
    {
        return 'hub:go-token:lic:'.hash('sha256', self::LICENSE);
    }

    private function licenseCalls(): int
    {
        return Http::recorded(fn (Request $r): bool => $r->url() === self::LICENSE_CREDENTIAL)->count();
    }

    public function test_an_unpaired_licensed_panel_asks_with_its_licence_key_unsigned(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            self::LICENSE_CREDENTIAL => Http::response($this->credential('jwt-lic')),
            // Defensive (not an Engine shape): a PanelAlpha Go catalog reply, see panelalpha-go docs/operating-go/catalog-api.md
            self::GO.'/api/catalog/v1/me' => Http::response(['data' => [
                'account' => 'acc_42', 'plan' => 'paid', 'token_expires_at' => now()->addHour()->toIso8601String(),
                'entitlements' => ['catalog' => true, 'ready_images' => true],
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/go/go-catalog.api.ts:101 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:101)
        $response = $this->actingAs(User::factory()->create())->getJson('/api/go');
        // CA reads: src/frontend/client-area/src/views/onboarding/go/go-catalog.api.ts:89 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:85-90)
        $response->assertOk()->assertExactJson([
            'connected' => true,
            'available' => true,
            'plan' => 'paid',
            'entitlements' => ['catalog' => true, 'ready_images' => true],
        ]);
        $this->assertStringNotContainsString('jwt-lic', (string) $response->getContent());

        Http::assertSent(fn (Request $r): bool => $r->url() === self::LICENSE_CREDENTIAL
            && $r->method() === 'POST'
            && $r->data() === ['purpose' => 'go', 'license_key' => self::LICENSE]
            && ! $r->hasHeader('X-Signature')
            && ! $r->hasHeader('X-Server-Id'));
        Http::assertSent(fn (Request $r): bool => $r->url() === self::GO.'/api/catalog/v1/me'
            && $r->header('Authorization') === ['Bearer jwt-lic']);
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::CREDENTIAL);
    }

    public function test_the_licence_token_is_kept_encrypted_until_five_minutes_before_it_ends(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::LICENSE_CREDENTIAL => Http::sequence()
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            ->push($this->credential('jwt-1'))
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            ->push($this->credential('jwt-2'))]);
        $token = app(GoToken::class);

        $this->assertSame('jwt-1', $token->get());
        $this->assertSame('jwt-1', $token->get());
        $this->assertSame(1, $this->licenseCalls());

        $kept = Cache::get($this->licenseCacheKey());
        $this->assertIsString($kept);
        $this->assertStringNotContainsString('jwt-1', $kept);
        $this->assertSame('jwt-1', Crypt::decryptString($kept));

        // 54 minutes in, the token is still kept; past 55 it is asked for again.
        $this->travel(54)->minutes();
        $this->assertSame('jwt-1', $token->get());
        $this->assertSame(1, $this->licenseCalls());
        $this->travel(2)->minutes();
        $this->assertSame('jwt-2', $token->get());
        $this->assertSame(2, $this->licenseCalls());
    }

    public function test_a_token_ending_within_five_minutes_is_used_but_not_kept(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::LICENSE_CREDENTIAL => Http::response($this->credential('jwt-short', 200))]);

        $this->assertSame('jwt-short', app(GoToken::class)->get());
        $this->assertNull(Cache::get($this->licenseCacheKey()));
    }

    public function test_a_refused_licence_is_not_connected_and_not_asked_again_for_ten_minutes(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::LICENSE_CREDENTIAL => Http::response(['message' => 'Forbidden.'], 403)]);
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/views/onboarding/go/go-catalog.api.ts:101 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:101)
        $status = $this->getJson('/api/go');
        // CA reads: src/frontend/client-area/src/views/onboarding/go/go-catalog.ts:121 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:85-90)
        $status->assertOk()->assertExactJson(['connected' => false, 'available' => false]);

        // CA: src/frontend/client-area/src/views/onboarding/go/go-catalog.api.ts:117 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:117)
        $apps = $this->getJson('/api/go/apps');
        $apps->assertStatus(409)->assertJsonPath('reason', 'hub_not_connected');

        $this->travel(9)->minutes();
        $this->expectNotConnected();
        $this->assertSame(1, $this->licenseCalls());

        // Ten minutes on, the licence is asked for again (it may have been paid for since).
        $this->travel(2)->minutes();
        $this->expectNotConnected();
        $this->assertSame(2, $this->licenseCalls());
        Http::assertNotSent(fn (Request $r): bool => str_starts_with($r->url(), self::GO));
    }

    public function test_a_refused_licence_never_forgets_the_pairing_or_touches_the_settings(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::LICENSE_CREDENTIAL => Http::response(['message' => 'Forbidden.'], 403)]);
        // A pairing half stored (no secret) is not a pairing: the licence path runs.
        app(HubPairing::class)->store('srv_1', 'the-secret', self::HUB, 'Acme');
        $settings = app(HubSettings::class);
        $settings->forget('hub.server_secret');
        $this->assertFalse(app(HubPairing::class)->isPaired());

        $this->expectNotConnected();

        $this->assertSame('srv_1', app(HubPairing::class)->serverId());
        $this->assertSame('Acme', app(HubPairing::class)->summary()['account_name']);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function tryLaterStatuses(): array
    {
        return [
            'the Hub limit' => [429],
            'Go or the licence server off' => [503],
            'a refused body' => [422],
            'a server error' => [500],
        ];
    }

    #[DataProvider('tryLaterStatuses')]
    public function test_a_hub_that_cannot_answer_now_is_unavailable_and_asked_again(int $status): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::LICENSE_CREDENTIAL => Http::response(['message' => 'Not now.'], $status)]);
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/views/onboarding/go/go-catalog.api.ts:101 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:101)
        $response = $this->getJson('/api/go');
        // CA reads: src/frontend/client-area/src/views/onboarding/go/go-catalog.ts:121 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:85-90)
        $response->assertOk()->assertExactJson(['connected' => true, 'available' => false]);

        // CA: src/frontend/client-area/src/views/onboarding/go/go-catalog.api.ts:45 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:45)
        $categories = $this->getJson('/api/go/categories');
        $categories->assertStatus(503)->assertJsonPath('reason', 'go_unavailable');

        // Nothing is remembered: each call asks the Hub.
        $this->assertSame(2, $this->licenseCalls());
        try {
            app(GoToken::class)->get();
            $this->fail('No token without a Hub answer.');
        } catch (GoUnavailable $e) {
            $this->assertStringContainsString('HTTP '.$status, $e->getMessage());
        }
        $this->assertSame(3, $this->licenseCalls());
    }

    public function test_a_hub_that_cannot_be_reached_is_unavailable(): void
    {
        // Defensive (not an Engine shape): Illuminate ConnectionException thrown by the HTTP client
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Connection refused'));

        try {
            app(GoToken::class)->get();
            $this->fail('No token without the Hub.');
        } catch (GoUnavailable $e) {
            $this->assertSame('The PanelAlpha Hub could not be reached.', $e->getMessage());
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }

        // CA: src/frontend/client-area/src/views/onboarding/go/go-catalog.api.ts:101 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:101)
        $response = $this->actingAs(User::factory()->create())->getJson('/api/go');
        // CA reads: src/frontend/client-area/src/views/onboarding/go/go-catalog.ts:121 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:85-90)
        $response->assertOk()->assertExactJson(['connected' => true, 'available' => false]);
    }

    public function test_a_200_without_a_token_is_unavailable(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::LICENSE_CREDENTIAL => Http::response(['token' => '', 'expires_at' => null])]);

        $this->expectException(GoUnavailable::class);
        app(GoToken::class)->get();
    }

    public function test_forgetting_drops_the_licence_token_and_go_refusing_one_asks_for_another(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            self::LICENSE_CREDENTIAL => Http::sequence()
                // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
                ->push($this->credential('jwt-old'))
                // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
                ->push($this->credential('jwt-new')),
            // Defensive (not an Engine shape): a PanelAlpha Go catalog reply, see panelalpha-go docs/operating-go/catalog-api.md
            self::GO.'/api/catalog/v1/categories' => Http::sequence()
                // Defensive (not an Engine shape): a PanelAlpha Go catalog reply, see panelalpha-go docs/operating-go/catalog-api.md
                ->push(['message' => 'Unauthenticated.'], 401)
                // Defensive (not an Engine shape): a PanelAlpha Go catalog reply, see panelalpha-go docs/operating-go/catalog-api.md
                ->push(['data' => [['name' => 'Notes', 'apps' => 3]]]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/go/go-catalog.api.ts:45 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:45)
        $response = $this->actingAs(User::factory()->create())->getJson('/api/go/categories');
        // CA reads: src/frontend/client-area/src/views/onboarding/go/go-catalog.ts:99 (the Go source; new CA views/onboarding/go/go-catalog.api.ts:45-46)
        $response->assertOk()->assertExactJson(['data' => [['name' => 'Notes', 'apps' => 3]]]);

        $this->assertSame(2, $this->licenseCalls());
        Http::assertSent(fn (Request $r): bool => $r->url() === self::GO.'/api/catalog/v1/categories'
            && $r->header('Authorization') === ['Bearer jwt-new']);
        $this->assertSame('jwt-new', Crypt::decryptString((string) Cache::get($this->licenseCacheKey())));

        app(GoToken::class)->forget();
        $this->assertNull(Cache::get($this->licenseCacheKey()));
    }

    public function test_forgetting_never_forgets_the_pairing(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            self::LICENSE_CREDENTIAL => Http::response($this->credential('jwt-lic')),
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            self::CREDENTIAL => Http::response($this->credential('jwt-paired')),
        ]);
        app(GoToken::class)->get();
        app(HubPairing::class)->store('srv_1', 'the-secret', self::HUB, 'Acme');
        $this->assertSame('jwt-paired', app(GoToken::class)->get());

        app(GoToken::class)->forget();

        $this->assertTrue(app(HubPairing::class)->isPaired());
        $this->assertNull(Cache::get($this->licenseCacheKey()));
        $this->assertNull(Cache::get('hub:go-token:'.hash('sha256', 'srv_1')));
    }

    public function test_each_licence_key_has_its_own_token(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::LICENSE_CREDENTIAL => Http::sequence()
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            ->push($this->credential('jwt-a'))
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            ->push($this->credential('jwt-b'))]);

        $this->assertSame('jwt-a', app(GoToken::class)->get());
        $this->panel->licenseKey = '  PA-LICENSE-ANOTHER-KEY  ';
        $this->assertSame('jwt-b', app(GoToken::class)->get());

        Http::assertSent(fn (Request $r): bool => $r->url() === self::LICENSE_CREDENTIAL && $r['license_key'] === 'PA-LICENSE-ANOTHER-KEY');
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function noLicence(): array
    {
        return ['none' => [null], 'empty' => [''], 'blank' => ['   ']];
    }

    #[DataProvider('noLicence')]
    public function test_neither_paired_nor_licensed_is_not_connected_and_calls_nobody(?string $license): void
    {
        $this->panel->licenseKey = $license;
        Http::fake();

        $this->assertFalse(app(GoToken::class)->canRequest());
        $this->expectNotConnected();
        app(GoToken::class)->forget();

        Http::assertNothingSent();
    }

    public function test_can_request_reads_only_the_settings(): void
    {
        Http::fake();

        $this->assertTrue(app(GoToken::class)->canRequest());
        $this->panel->licenseKey = null;
        $this->assertFalse(app(GoToken::class)->canRequest());
        app(HubPairing::class)->store('srv_1', 'the-secret', self::HUB, 'Acme');
        $this->assertTrue(app(GoToken::class)->canRequest());

        Http::assertNothingSent();
    }

    private function expectNotConnected(): void
    {
        try {
            app(GoToken::class)->get();
            $this->fail('The panel is not connected.');
        } catch (GoNotConnected $e) {
            $this->assertSame('Connect to PanelAlpha Hub to install apps from PanelAlpha GO!', $e->getMessage());
        }
    }
}
