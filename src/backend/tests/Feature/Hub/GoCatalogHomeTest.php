<?php

namespace Tests\Feature\Hub;

use App\Models\User;
use App\Support\HubGoCatalogAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Access\NoGoCatalogAccess;
use PanelAlpha\ClientArea\Contracts\GoCatalogAccess;
use PanelAlpha\Hub\Contracts\HubPanel;
use PanelAlpha\Hub\HubPairing;
use Tests\TestCase;
use Tests\Unit\Packages\Hub\StubHubPanel;

/**
 * `/home` `app.go_catalog`: the onboarding offers PanelAlpha Go when the panel
 * is paired with the Hub or has a licence key (a paid edition; here a stub
 * `HubPanel`, Community has none). It is read from the settings only: neither
 * the Hub nor Go is called.
 */
final class GoCatalogHomeTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['hub.url' => self::HUB]);
    }

    public function test_the_host_binds_the_hub_answer_over_the_controllers_default(): void
    {
        $this->assertInstanceOf(HubGoCatalogAccess::class, app(GoCatalogAccess::class));
        $this->assertFalse((new NoGoCatalogAccess)->available());
    }

    public function test_community_offers_go_only_while_paired(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247 (`Api.cached(...).get('/home')`; the new CA's shared/session/session.api.ts:218)
        $unpaired = $this->getJson('/api/home')->assertOk();
        // CA reads: src/frontend/client-area/src/shared/session/home-access.ts:81 (the Go source; go_catalog is new, read by the new CA's shared/session/home-access.ts:37)
        $unpaired->assertJsonPath('app.go_catalog', false);

        app(HubPairing::class)->store('srv_1', 'the-secret', self::HUB, 'Acme');
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247 (`Api.cached(...).get('/home')`; the new CA's shared/session/session.api.ts:218)
        $paired = $this->getJson('/api/home')->assertOk();
        // CA reads: src/frontend/client-area/src/shared/session/home-access.ts:81 (the Go source; go_catalog is new, read by the new CA's shared/session/home-access.ts:37)
        $paired->assertJsonPath('app.go_catalog', true);

        app(HubPairing::class)->forget();
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247 (`Api.cached(...).get('/home')`; the new CA's shared/session/session.api.ts:218)
        $forgotten = $this->getJson('/api/home')->assertOk();
        // CA reads: src/frontend/client-area/src/shared/session/home-access.ts:81 (the Go source; go_catalog is new, read by the new CA's shared/session/home-access.ts:37)
        $forgotten->assertJsonPath('app.go_catalog', false);

        Http::assertNothingSent();
    }

    public function test_a_licence_key_offers_go_without_a_pairing_or_a_call(): void
    {
        Http::fake();
        $this->app->instance(HubPanel::class, new StubHubPanel(product: HubPanel::SINGLE_SERVER, licenseKey: 'PA-LICENSE-0123456789'));
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247 (`Api.cached(...).get('/home')`; the new CA's shared/session/session.api.ts:218)
        $home = $this->getJson('/api/home')->assertOk();
        // CA reads: src/frontend/client-area/src/shared/session/home-access.ts:81 (the Go source; go_catalog is new, read by the new CA's shared/session/home-access.ts:37)
        $home->assertJsonPath('app.go_catalog', true);
        // CA reads: src/frontend/client-area/src/shared/session/home-access.ts:86 (app.hub_paired: the licence is no pairing)
        $home->assertJsonPath('app.hub_paired', false);

        Http::assertNothingSent();
    }

    public function test_a_guest_gets_no_flag(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247 (`Api.cached(...).get('/home')`; the new CA's shared/session/session.api.ts:218)
        $guest = $this->getJson('/api/home')->assertOk();
        // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:247 (the Go source is a signed-in user's)
        $guest->assertJsonMissingPath('app.go_catalog');
    }
}
