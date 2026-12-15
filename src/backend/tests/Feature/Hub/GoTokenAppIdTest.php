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
 * The GO! token by the panel's install id (hub-connect-contract.md §10,
 * `POST /api/panel/v1/go-token {app_id}`): signed while paired, unsigned with
 * the `app_id` alone when the panel is not paired but has a licence key, and
 * the older `/credential` and `/license-credential` on a Hub without the route
 * (404). The panel here is a stub `HubPanel` with an install id.
 */
final class GoTokenAppIdTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const GO = 'https://go.test';

    private const SECRET = 'the-server-secret';

    private const APP_ID = '0f8fad5b-d9cb-469f-a165-70867728950e';

    private const LICENSE = 'PA-LICENSE-0123456789';

    private const GO_TOKEN = self::HUB.'/api/panel/v1/go-token';

    private const CREDENTIAL = self::HUB.'/api/panel/v1/credential';

    private const LICENSE_CREDENTIAL = self::HUB.'/api/panel/v1/license-credential';

    private StubHubPanel $panel;

    protected function setUp(): void
    {
        parent::setUp();

        config(['hub.url' => self::HUB, 'hub.go_url' => self::GO]);
        Cache::flush();
        $this->panel = new StubHubPanel(product: HubPanel::BUSINESS, licenseKey: self::LICENSE, appId: strtoupper(self::APP_ID));
        $this->app->instance(HubPanel::class, $this->panel);
    }

    private function pair(): void
    {
        app(HubPairing::class)->store('srv_1', self::SECRET, self::HUB, 'Acme');
    }

    /**
     * A PanelAlpha Hub go-token answer (hub-connect-contract §10).
     *
     * @return array{token: string, expires_at: string, plan: string}
     */
    private function goToken(string $token, string $plan = 'paid'): array
    {
        return ['token' => $token, 'expires_at' => now()->addHour()->toIso8601String(), 'plan' => $plan];
    }

    private function pairedCacheKey(): string
    {
        return 'hub:go-token:'.hash('sha256', 'srv_1');
    }

    private function installCacheKey(): string
    {
        return 'hub:go-token:app:'.hash('sha256', self::APP_ID."\n".self::LICENSE);
    }

    private function calls(string $url): int
    {
        return Http::recorded(fn (Request $r): bool => $r->url() === $url)->count();
    }

    private function isUnsignedGoToken(Request $r): bool
    {
        return $r->url() === self::GO_TOKEN
            && $r->method() === 'POST'
            && $r->data() === ['app_id' => self::APP_ID]
            && ! str_contains($r->body(), self::LICENSE)
            && ! $r->hasHeader('X-Signature')
            && ! $r->hasHeader('X-Server-Id')
            && ! $r->hasHeader('X-Timestamp');
    }

    // Paired: the signed go-token

    public function test_a_paired_panel_asks_the_signed_go_token_for_its_install_id(): void
    {
        $this->pair();
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::GO_TOKEN => Http::response($this->goToken('jwt-paired'))]);

        $this->assertSame('jwt-paired', app(GoToken::class)->get());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r): bool {
            if ($r->url() !== self::GO_TOKEN) {
                return false;
            }
            $timestamp = $r->header('X-Timestamp')[0];
            $canonical = implode("\n", ['POST', 'api/panel/v1/go-token', $timestamp, hash('sha256', $r->body())]);

            return $r->body() === '{"app_id":"'.self::APP_ID.'"}'
                && $r->header('X-Server-Id') === ['srv_1']
                && abs((int) $timestamp - time()) <= 5
                && $r->header('X-Signature') === [hash_hmac('sha256', $canonical, self::SECRET)];
        });
        $kept = Cache::get($this->pairedCacheKey());
        $this->assertIsString($kept);
        $this->assertSame('jwt-paired', Crypt::decryptString($kept));
        $this->assertNull(Cache::get($this->installCacheKey()));
    }

    public function test_a_hub_without_go_token_gives_a_paired_panel_the_signed_credential(): void
    {
        $this->pair();
        Http::fake([
            // Defensive (not an Engine shape): an older PanelAlpha Hub without the route, see hub/docs/hub-connect-contract.md §10
            self::GO_TOKEN => Http::response(['message' => 'Not Found'], 404),
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            self::CREDENTIAL => Http::response(['token' => 'jwt-credential', 'expires_at' => now()->addHour()->toIso8601String()]),
        ]);

        $this->assertSame('jwt-credential', app(GoToken::class)->get());
        $this->assertSame('jwt-credential', app(GoToken::class)->get());

        $this->assertSame(1, $this->calls(self::GO_TOKEN));
        $this->assertSame(1, $this->calls(self::CREDENTIAL));
        Http::assertSent(function (Request $r): bool {
            if ($r->url() !== self::CREDENTIAL) {
                return false;
            }
            $canonical = implode("\n", ['POST', 'api/panel/v1/credential', $r->header('X-Timestamp')[0], hash('sha256', $r->body())]);

            return $r['purpose'] === 'go'
                && $r->header('X-Server-Id') === ['srv_1']
                && $r->header('X-Signature') === [hash_hmac('sha256', $canonical, self::SECRET)];
        });
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::LICENSE_CREDENTIAL);
        $this->assertSame('jwt-credential', Crypt::decryptString((string) Cache::get($this->pairedCacheKey())));
    }

    public function test_a_hub_that_forgot_the_pairing_on_go_token_disconnects_the_panel(): void
    {
        $this->pair();
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, a 401 means the Hub no longer knows this server (hub-connect-contract.md §10)
        Http::fake([self::GO_TOKEN => Http::response(['message' => 'Unknown server.'], 401)]);

        $this->expectNotConnected();

        $this->assertFalse(app(HubPairing::class)->isPaired());
        // Neither the older call nor the licence rescues it in the same call.
        Http::assertSentCount(1);
    }

    /**
     * Every panel has an install id, so one that cannot be read means the
     * settings cannot: "try later", and no call goes out without it.
     */
    public function test_a_paired_panel_whose_install_id_cannot_be_read_tries_later_and_asks_nothing(): void
    {
        $this->pair();
        $this->panel->appId = null;
        Http::fake();

        $this->expectUnavailableWithoutACall();

        $this->assertTrue(app(HubPairing::class)->isPaired());
    }

    // Not paired, with a licence key: the unsigned go-token

    public function test_an_unpaired_licensed_panel_asks_the_unsigned_go_token_with_its_install_id_only(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            self::GO_TOKEN => Http::response($this->goToken('jwt-install')),
            // Defensive (not an Engine shape): a PanelAlpha Go catalog reply, see panelalpha-go docs/operating-go/catalog-api.md
            self::GO.'/api/catalog/v1/me' => Http::response(['data' => [
                'account' => 'lic_1', 'plan' => 'paid', 'token_expires_at' => now()->addHour()->toIso8601String(),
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
        $this->assertStringNotContainsString('jwt-install', (string) $response->getContent());

        Http::assertSent(fn (Request $r): bool => $this->isUnsignedGoToken($r));
        Http::assertSent(fn (Request $r): bool => $r->url() === self::GO.'/api/catalog/v1/me'
            && $r->header('Authorization') === ['Bearer jwt-install']);
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::LICENSE_CREDENTIAL || $r->url() === self::CREDENTIAL);

        $kept = Cache::get($this->installCacheKey());
        $this->assertIsString($kept);
        $this->assertStringNotContainsString('jwt-install', $kept);
        $this->assertSame('jwt-install', Crypt::decryptString($kept));
        $this->assertNull(Cache::get('hub:go-token:lic:'.hash('sha256', self::LICENSE)));
    }

    public function test_an_unpaired_refusal_is_not_connected_not_asked_again_for_ten_minutes_and_keeps_the_pairing(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::GO_TOKEN => Http::response(['message' => 'Forbidden.'], 403)]);
        // A pairing half stored (no secret) is not a pairing: the unpaired path runs.
        app(HubPairing::class)->store('srv_1', self::SECRET, self::HUB, 'Acme');
        app(HubSettings::class)->forget('hub.server_secret');
        $this->assertFalse(app(HubPairing::class)->isPaired());

        $this->expectNotConnected();
        $this->travel(9)->minutes();
        $this->expectNotConnected();
        $this->assertSame(1, $this->calls(self::GO_TOKEN));

        // Ten minutes on, the install is asked for again (it may have been paid for since).
        $this->travel(2)->minutes();
        $this->expectNotConnected();
        $this->assertSame(2, $this->calls(self::GO_TOKEN));

        Http::assertSent(fn (Request $r): bool => $this->isUnsignedGoToken($r));
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::LICENSE_CREDENTIAL);
        $this->assertSame('srv_1', app(HubPairing::class)->serverId());
        $this->assertSame('Acme', app(HubPairing::class)->summary()['account_name']);
    }

    public function test_a_hub_without_go_token_gives_an_unpaired_panel_the_licence_credential(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): an older PanelAlpha Hub without the route, see hub/docs/hub-connect-contract.md §10
            self::GO_TOKEN => Http::response(['message' => 'Not Found'], 404),
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            self::LICENSE_CREDENTIAL => Http::response(['token' => 'jwt-lic', 'expires_at' => now()->addHour()->toIso8601String()]),
        ]);

        $this->assertSame('jwt-lic', app(GoToken::class)->get());
        $this->assertSame('jwt-lic', app(GoToken::class)->get());

        $this->assertSame(1, $this->calls(self::GO_TOKEN));
        $this->assertSame(1, $this->calls(self::LICENSE_CREDENTIAL));
        Http::assertSent(fn (Request $r): bool => $r->url() === self::LICENSE_CREDENTIAL
            && $r->data() === ['purpose' => 'go', 'license_key' => self::LICENSE]
            && ! $r->hasHeader('X-Signature'));
        $this->assertSame('jwt-lic', Crypt::decryptString((string) Cache::get('hub:go-token:lic:'.hash('sha256', self::LICENSE))));
        $this->assertNull(Cache::get($this->installCacheKey()));
    }

    public function test_a_licence_the_older_hub_refused_is_not_asked_again_on_either_path_for_ten_minutes(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): an older PanelAlpha Hub without the route, see hub/docs/hub-connect-contract.md §10
            self::GO_TOKEN => Http::response(['message' => 'Not Found'], 404),
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            self::LICENSE_CREDENTIAL => Http::response(['message' => 'Forbidden.'], 403),
        ]);

        $this->expectNotConnected();
        $this->expectNotConnected();

        Http::assertSentCount(2);
    }

    public function test_an_unpaired_panel_whose_install_id_cannot_be_read_tries_later_and_asks_nothing(): void
    {
        $this->panel->appId = '  ';
        Http::fake();

        $this->expectUnavailableWithoutACall();
    }

    /**
     * @return array<string, array{0: bool, 1: int}>
     */
    public static function tryLater(): array
    {
        return [
            'unpaired, the Hub limit' => [false, 429],
            'unpaired, the licence server not answering' => [false, 503],
            'unpaired, a server error' => [false, 500],
            'paired, the Hub limit' => [true, 429],
            'paired, Go not configured on the Hub' => [true, 503],
        ];
    }

    #[DataProvider('tryLater')]
    public function test_a_hub_that_cannot_answer_now_is_unavailable_and_asked_again(bool $paired, int $status): void
    {
        if ($paired) {
            $this->pair();
        }
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::GO_TOKEN => Http::response(['message' => 'Not now.'], $status)]);

        foreach ([1, 2] as $call) {
            try {
                app(GoToken::class)->get();
                $this->fail('No token without a Hub answer.');
            } catch (GoUnavailable $e) {
                $this->assertStringContainsString('HTTP '.$status, $e->getMessage());
            }
            $this->assertSame($call, $this->calls(self::GO_TOKEN));
        }

        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::CREDENTIAL || $r->url() === self::LICENSE_CREDENTIAL);
        $this->assertSame($paired, app(HubPairing::class)->isPaired());
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function pairedOrNot(): array
    {
        return ['unpaired' => [false], 'paired' => [true]];
    }

    #[DataProvider('pairedOrNot')]
    public function test_a_hub_that_cannot_be_reached_is_unavailable(bool $paired): void
    {
        if ($paired) {
            $this->pair();
        }
        // Defensive (not an Engine shape): Illuminate ConnectionException thrown by the HTTP client
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Connection refused'));

        try {
            app(GoToken::class)->get();
            $this->fail('No token without the Hub.');
        } catch (GoUnavailable $e) {
            $this->assertSame('The PanelAlpha Hub could not be reached.', $e->getMessage());
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }
        $this->assertSame($paired, app(HubPairing::class)->isPaired());
    }

    // The kept tokens

    public function test_the_paired_and_the_unpaired_tokens_are_kept_apart_and_forget_drops_both(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::GO_TOKEN => Http::sequence()
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            ->push($this->goToken('jwt-install'))
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            ->push($this->goToken('jwt-paired', 'free'))
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            ->push($this->goToken('jwt-paired-2', 'free'))]);

        $this->assertSame('jwt-install', app(GoToken::class)->get());

        // Paired now: the install's kept token is not the pairing's.
        $this->pair();
        $this->assertSame('jwt-paired', app(GoToken::class)->get());
        $this->assertSame('jwt-paired', app(GoToken::class)->get());
        $this->assertSame(2, $this->calls(self::GO_TOKEN));
        $this->assertSame('jwt-install', Crypt::decryptString((string) Cache::get($this->installCacheKey())));
        $this->assertSame('jwt-paired', Crypt::decryptString((string) Cache::get($this->pairedCacheKey())));

        app(GoToken::class)->forget();

        $this->assertNull(Cache::get($this->installCacheKey()));
        $this->assertNull(Cache::get($this->pairedCacheKey()));
        $this->assertTrue(app(HubPairing::class)->isPaired());
        $this->assertSame('jwt-paired-2', app(GoToken::class)->get());
    }

    public function test_a_changed_licence_key_asks_the_hub_again(): void
    {
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::GO_TOKEN => Http::sequence()
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            ->push($this->goToken('jwt-a'))
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            ->push($this->goToken('jwt-b'))]);

        $this->assertSame('jwt-a', app(GoToken::class)->get());
        $this->panel->licenseKey = 'PA-LICENSE-ANOTHER-KEY';
        $this->assertSame('jwt-b', app(GoToken::class)->get());

        Http::assertNotSent(fn (Request $r): bool => str_contains($r->body(), 'PA-LICENSE'));
    }

    // Community

    public function test_an_unpaired_community_panel_never_calls_the_hub(): void
    {
        $this->app->instance(HubPanel::class, new StubHubPanel(product: HubPanel::COMMUNITY, appId: self::APP_ID));
        Http::fake();

        $this->assertFalse(app(GoToken::class)->canRequest());
        $this->expectNotConnected();
        app(GoToken::class)->forget();

        Http::assertNothingSent();
    }

    public function test_can_request_still_reads_only_the_pairing_the_licence_key_and_the_licence_state(): void
    {
        Http::fake();

        $this->assertTrue(app(GoToken::class)->canRequest());
        $this->panel->licenseKey = null;
        $this->assertFalse(app(GoToken::class)->canRequest());
        $this->panel->paidLicence = true;
        $this->assertTrue(app(GoToken::class)->canRequest());
        $this->panel->paidLicence = false;
        $this->pair();
        $this->assertTrue(app(GoToken::class)->canRequest());

        Http::assertNothingSent();
    }

    // A licence bound to the install id (licensing v2, no licence key)

    public function test_an_unpaired_panel_with_a_paid_licence_and_no_key_asks_the_unsigned_go_token(): void
    {
        // A licensed Multi panel stores no key and cannot pair.
        $this->panel->licenseKey = null;
        $this->panel->paidLicence = true;
        Http::fake([
            // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
            self::GO_TOKEN => Http::response($this->goToken('jwt-v2')),
        ]);

        $this->assertTrue(app(GoToken::class)->canRequest());
        $this->assertSame('jwt-v2', app(GoToken::class)->get());
        // Kept: the second read asks nothing.
        $this->assertSame('jwt-v2', app(GoToken::class)->get());

        $this->assertSame(1, $this->calls(self::GO_TOKEN));
        Http::assertSent(fn (Request $r): bool => $this->isUnsignedGoToken($r));
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::LICENSE_CREDENTIAL || $r->url() === self::CREDENTIAL);

        app(GoToken::class)->forget();
        $this->assertSame('jwt-v2', app(GoToken::class)->get());
        $this->assertSame(2, $this->calls(self::GO_TOKEN));
    }

    public function test_a_refused_licence_without_a_key_is_not_connected_for_ten_minutes(): void
    {
        $this->panel->licenseKey = null;
        $this->panel->paidLicence = true;
        // Defensive (not an Engine shape): a PanelAlpha Hub reply, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::GO_TOKEN => Http::response(['message' => 'Forbidden.'], 403)]);

        $this->expectNotConnected();
        $this->travel(9)->minutes();
        $this->expectNotConnected();
        $this->assertSame(1, $this->calls(self::GO_TOKEN));
    }

    public function test_a_hub_without_go_token_has_nothing_for_a_panel_without_a_key(): void
    {
        $this->panel->licenseKey = null;
        $this->panel->paidLicence = true;
        // Defensive (not an Engine shape): an older PanelAlpha Hub without the route, see hub/docs/hub-connect-contract.md §10
        Http::fake([self::GO_TOKEN => Http::response(['message' => 'Not Found'], 404)]);

        try {
            app(GoToken::class)->get();
            $this->fail('Expected GoUnavailable.');
        } catch (GoUnavailable $e) {
            $this->assertSame('The PanelAlpha Hub gave no Go token (HTTP 404).', $e->getMessage());
        }
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::LICENSE_CREDENTIAL);
    }

    public function test_an_unpaired_panel_without_a_key_or_a_paid_licence_never_calls_the_hub(): void
    {
        $this->panel->licenseKey = null;
        $this->panel->paidLicence = false;
        Http::fake();

        $this->assertFalse(app(GoToken::class)->canRequest());
        $this->expectNotConnected();

        Http::assertNothingSent();
    }

    private function expectUnavailableWithoutACall(): void
    {
        try {
            app(GoToken::class)->get();
            $this->fail('Expected GoUnavailable.');
        } catch (GoUnavailable $e) {
            $this->assertSame('The panel\'s install id could not be read.', $e->getMessage());
        }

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
