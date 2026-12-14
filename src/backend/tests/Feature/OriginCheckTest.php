<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A state-changing API request from another site is refused even when it
 * carries the session cookie and the CSRF token: Sanctum reads `Origin` /
 * `Referer` only to decide statefulness, it never refuses a foreign one.
 * `Origin` wins over `Referer`, the panel's own hosts (the one the
 * browser used, its saved URL and the Sanctum stateful list) pass, and a
 * request with neither header is a script, not a browser.
 *
 * @see src/backend/app/Http/Middleware/RefuseForeignOrigin.php
 */
final class OriginCheckTest extends TestCase
{
    use RefreshDatabase;

    private const array LABEL = ['title' => 'origin-check', 'color' => '#112233'];

    private function user(): User
    {
        return User::factory()->create();
    }

    public function test_a_write_from_another_site_is_refused(): void
    {
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        // CA reads: src/frontend/client-area/src/entities/label/ui/InstanceLabels.vue:232 (`message` when there are no field errors)
        $this->actingAs($this->user())
            ->withHeader('Origin', 'https://evil.example.com')
            ->postJson('/api/labels', self::LABEL)
            ->assertStatus(403)
            ->assertJsonPath('message', 'Origin mismatch.');

        $this->assertDatabaseCount('labels', 0);
    }

    public function test_a_foreign_origin_is_refused_even_when_the_referer_is_the_panels_own(): void
    {
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($this->user())
            ->withHeaders([
                'Origin' => 'https://evil.example.com',
                'Referer' => 'http://localhost/',
            ])
            ->postJson('/api/labels', self::LABEL)
            ->assertStatus(403);

        $this->assertDatabaseCount('labels', 0);
    }

    public function test_a_foreign_referer_alone_is_refused(): void
    {
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($this->user())
            ->withHeader('Referer', 'https://evil.example.com/page')
            ->postJson('/api/labels', self::LABEL)
            ->assertStatus(403);

        $this->assertDatabaseCount('labels', 0);
    }

    public function test_the_panels_own_origin_passes(): void
    {
        Setting::set('userapp.url', 'https://panel.example.test');

        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($this->user())
            ->withHeader('Origin', 'https://panel.example.test')
            ->postJson('/api/labels', self::LABEL)
            ->assertOk();

        $this->assertDatabaseCount('labels', 1);
    }

    public function test_the_host_the_browser_used_passes_behind_the_panels_own_domain(): void
    {
        // No stored URL and the default APP_URL: only the request's host names the panel.
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($this->user())
            ->withHeader('Origin', 'https://panel.example.test')
            ->postJson('https://panel.example.test/api/labels', self::LABEL)
            ->assertOk();
    }

    /**
     * The panel's saved URL and APP_URL name an address that is gone, and the admin opens the Admin Area on the panel's IP
     * at `:8443`. The container nginx forwards the Host without the port and the port the visitor used in X-Forwarded-Port (from
     * the trusted front proxy only): that address is the panel's own, so the write passes and the session is kept, and the admin can save the right URL from the Admin Area.
     */
    public function test_a_write_on_the_port_the_visitor_used_passes_when_the_saved_url_is_dead(): void
    {
        $this->deadSavedUrl();

        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($this->user())
            ->withHeaders($this->fromVisitorPort('https://'.TestNetwork::DOCUMENTATION_3.':8443', '8443'))
            ->postJson('http://'.TestNetwork::DOCUMENTATION_3.'/api/labels', self::LABEL)
            ->assertOk();

        $this->assertDatabaseCount('labels', 1);
    }

    public function test_the_address_with_the_port_the_visitor_used_keeps_its_session(): void
    {
        $this->deadSavedUrl();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247 (same-origin /home)
        $response = $this->withHeaders($this->fromVisitorPort('https://'.TestNetwork::DOCUMENTATION_3.':8443', '8443'))
            ->getJson('http://'.TestNetwork::DOCUMENTATION_3.'/api/home')
            ->assertOk();

        $this->assertNotNull(
            collect($response->headers->getCookies())->first(fn ($cookie): bool => $cookie->getName() === config('session.cookie')),
            'a request from the address the visitor used must be stateful (start a session)',
        );
    }

    public function test_the_forwarded_port_does_not_let_another_origin_through(): void
    {
        $this->deadSavedUrl();
        $cases = [
            // Another site on the same port.
            ['https://evil.example.com:8443', '8443'],
            // The panel's IP on a port the visitor did not use.
            ['https://'.TestNetwork::DOCUMENTATION_3.':8443', '443'],
            // Not a port.
            ['https://'.TestNetwork::DOCUMENTATION_3.':8443', '8443, 443'],
            // No port: nginx sends none for a peer that is not the trusted front proxy.
            ['https://'.TestNetwork::DOCUMENTATION_3.':8443', ''],
        ];

        foreach ($cases as [$origin, $port]) {
            // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
            // CA reads: src/frontend/client-area/src/entities/label/ui/InstanceLabels.vue:232 (`message` when there are no field errors)
            $this->actingAs($this->user())
                ->withHeaders($this->fromVisitorPort($origin, $port))
                ->postJson('http://'.TestNetwork::DOCUMENTATION_3.'/api/labels', self::LABEL)
                ->assertStatus(403)
                ->assertJsonPath('message', 'Origin mismatch.');
        }

        $this->assertDatabaseCount('labels', 0);
    }

    /**
     * nginx alone decides whether the port counts (the app's peer is always that nginx): the trusted front proxy's
     * X-Forwarded-Port, else none, and every location that passes a request to the app sets it, so a visitor's own header never
     * gets through one that does not.
     */
    public function test_nginx_forwards_the_visitor_port_from_a_trusted_front_proxy_only_on_every_way_to_the_app(): void
    {
        $nginx = (string) file_get_contents(base_path('../config/nginx.conf'));

        $this->assertMatchesRegularExpression(
            '#\n        set \$panelalpha_front_port "";\n        if \(\$realip_remote_addr != \$remote_addr\) \{[^}]*\n            set \$panelalpha_front_port \$http_x_forwarded_port;\n[^}]*\}#',
            $nginx,
        );

        $this->assertGreaterThanOrEqual(6, preg_match_all('#\n        location [^\n]*\{\n(?:(?!\n        \}).)*?proxy_pass http://'.preg_quote(TestNetwork::LOOPBACK, '#').':82[;/]#s', $nginx, $locations));
        foreach ($locations[0] as $location) {
            $this->assertStringContainsString('proxy_set_header X-Forwarded-Port $panelalpha_front_port;', $location, strtok(trim($location), "\n"));
        }
        $this->assertSame(substr_count($nginx, 'proxy_pass http://'.TestNetwork::LOOPBACK.':82'), count($locations[0]), 'every proxy to the app is a location of its own');
    }

    /** The saved URL, APP_URL and the stateful list all name an address the panel no longer answers on. */
    private function deadSavedUrl(): void
    {
        Setting::set('userapp.url', 'https://gone.example.test');
        config(['app.url' => 'https://gone.example.test', 'sanctum.stateful' => ['gone.example.test', 'gone.example.test:8443']]);
    }

    /**
     * What the container nginx sends for a visitor of `$origin` through the trusted Engine front: its own loopback as the peer
     * (real_ip is the front server's alone), the visitor's address in X-Forwarded-For, https and the visitor's port.
     *
     * @return array<string, string>
     */
    private function fromVisitorPort(string $origin, string $port): array
    {
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK]);

        return ['Origin' => $origin, 'X-Forwarded-For' => TestNetwork::public(7), 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => $port];
    }

    public function test_a_stateful_dev_origin_passes(): void
    {
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($this->user())
            ->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            ->postJson('/api/labels', self::LABEL)
            ->assertOk();
    }

    public function test_a_script_with_neither_header_passes(): void
    {
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($this->user())
            ->postJson('/api/labels', self::LABEL)
            ->assertOk();
    }

    public function test_a_read_from_another_site_is_not_refused(): void
    {
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:15 (the CA reads labels from the `/instances` payload; no direct `GET /labels`)
        $this->actingAs($this->user())
            ->withHeader('Origin', 'https://evil.example.com')
            ->getJson('/api/labels')
            ->assertOk();
    }
}
