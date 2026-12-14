<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The Engine proxy terminates TLS and forwards
 * `X-Forwarded-Proto`. nginx forwards that header only from a trusted front
 * proxy (an untrusted peer's value is replaced with the real scheme), the host
 * app trusts it only from the container nginx (loopback), and the session
 * cookie is Secure when the request is https. The request's trusted scheme
 * decides, not APP_URL.
 *
 * The spoof is proven here and in the real image by
 * `backend/scripts/check-container-config.sh`; the client-area build must not
 * bake a build-time websocket host (`packages/client-area/src/main.js:22-32`
 * reads it from `window.location` at runtime).
 *
 * @see src/config/nginx.conf
 * @see src/backend/bootstrap/app.php
 * @see src/backend/app/Http/Middleware/SetSecureSessionCookie.php
 */
final class ForwardedProtoTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The SPA's same-origin calls reach a stateful API.
        config(['sanctum.stateful' => [TestNetwork::LOOPBACK]]);
    }

    private function sessionCookie(TestResponse $response): ?Cookie
    {
        return collect($response->headers->getCookies())
            ->first(fn (Cookie $cookie): bool => $cookie->getName() === config('session.cookie'));
    }

    private function csrfCookie(TestResponse $response): ?Cookie
    {
        return collect($response->headers->getCookies())
            ->first(fn (Cookie $cookie): bool => $cookie->getName() === 'XSRF-TOKEN');
    }

    /**
     * The visitor's https through the Engine's TLS front and the container
     * nginx: both cookies are Secure, whatever APP_URL says.
     */
    public function test_both_cookies_are_secure_on_an_https_request_through_the_container_nginx(): void
    {
        config(['app.url' => 'http://panel.example.com']);
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247 (same-origin /home)
        $response = $this->getJson('/api/home', [
            'Origin' => 'http://'.TestNetwork::LOOPBACK,
            'X-Forwarded-For' => TestNetwork::public(9),
            'X-Forwarded-Proto' => 'https',
        ])->assertOk();

        $session = $this->sessionCookie($response);
        $this->assertNotNull($session, 'a stateful request must start a session');
        $this->assertTrue($session->isSecure(), 'the session cookie must be Secure');
        $this->assertTrue($this->csrfCookie($response)?->isSecure() ?? false, 'the XSRF-TOKEN cookie must be Secure');
    }

    /**
     * The request's scheme decides, not APP_URL: a request that is really http
     * (nginx sends such a visitor of an https panel to https first) gets cookies
     * the browser sends back.
     */
    public function test_an_https_panel_url_does_not_mark_a_plain_http_request_secure(): void
    {
        config(['app.url' => 'https://panel.example.com']);
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:220
        $response = $this->get('/api/csrf-cookie', [
            'X-Forwarded-For' => TestNetwork::public(9),
            'X-Forwarded-Proto' => 'http',
        ])->assertNoContent();

        $this->assertFalse($this->sessionCookie($response)?->isSecure() ?? true);
        $this->assertFalse($this->csrfCookie($response)?->isSecure() ?? true);
    }

    public function test_the_csrf_cookie_route_honours_a_trusted_proxy_https(): void
    {
        config(['app.url' => 'http://panel.example.com']);
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:220
        $response = $this->get('/api/csrf-cookie', [
            'X-Forwarded-For' => TestNetwork::public(9),
            'X-Forwarded-Proto' => 'https',
        ])->assertNoContent();

        $this->assertTrue($this->sessionCookie($response)?->isSecure() ?? false);
        $this->assertTrue($this->csrfCookie($response)?->isSecure() ?? false);
    }

    /** A panel served over http on purpose keeps cookies the browser sends back. */
    public function test_the_csrf_cookie_route_stays_insecure_under_an_http_panel_url(): void
    {
        config(['app.url' => 'http://panel.example.com']);
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::public(7)]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:220
        $response = $this->get('/api/csrf-cookie')->assertNoContent();

        $this->assertFalse($this->sessionCookie($response)?->isSecure() ?? true);
        $this->assertFalse($this->csrfCookie($response)?->isSecure() ?? true);
    }

    public function test_a_spoofed_forwarded_proto_from_an_untrusted_peer_is_ignored(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247 (same-origin /home)
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::public(7)]);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home', [
            'Origin' => 'http://'.TestNetwork::LOOPBACK,
            'X-Forwarded-Proto' => 'https',
        ])->assertOk();

        $cookie = $this->sessionCookie($response);
        $this->assertNotNull($cookie, 'a stateful request must start a session');
        $this->assertFalse($cookie->isSecure(), 'an untrusted X-Forwarded-Proto must not mark the cookie Secure');
    }

    public function test_a_spoofed_forwarded_for_cannot_make_an_untrusted_peer_look_trusted(): void
    {
        // A public peer claims its own address is loopback and then sends
        // https. Both headers are ignored.
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::public(7)]);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home', [
            'Origin' => 'http://'.TestNetwork::LOOPBACK,
            'X-Forwarded-For' => TestNetwork::LOOPBACK,
            'X-Forwarded-Proto' => 'https',
        ])->assertOk();

        $cookie = $this->sessionCookie($response);
        $this->assertNotNull($cookie);
        $this->assertFalse($cookie->isSecure());
    }

    public function test_a_trusted_proxy_https_is_honoured(): void
    {
        // The container nginx is the only trusted peer.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK]);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home', [
            'Origin' => 'http://'.TestNetwork::LOOPBACK,
            'X-Forwarded-For' => TestNetwork::public(9),
            'X-Forwarded-Proto' => 'https',
        ])->assertOk();

        $cookie = $this->sessionCookie($response);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure(), 'a trusted proxy https must mark the session cookie Secure');
    }

    public function test_a_trusted_proxy_without_forwarded_proto_stays_http(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK]);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home', [
            'Origin' => 'http://'.TestNetwork::LOOPBACK,
            'X-Forwarded-For' => TestNetwork::public(9),
        ])->assertOk();

        $cookie = $this->sessionCookie($response);
        $this->assertNotNull($cookie);
        $this->assertFalse($cookie->isSecure(), 'without X-Forwarded-Proto the request is http');
    }

    public function test_an_explicit_session_secure_setting_is_kept(): void
    {
        // An operator's SESSION_SECURE_COOKIE=true is not overridden by an
        // untrusted peer's http.
        config(['session.secure' => true]);
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::public(7)]);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home', ['Origin' => 'http://'.TestNetwork::LOOPBACK])->assertOk();

        $cookie = $this->sessionCookie($response);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure());
    }

    public function test_an_explicit_insecure_session_setting_is_kept(): void
    {
        // An operator's SESSION_SECURE_COOKIE=false must not be flipped to
        // Secure by the trusted X-Forwarded-Proto: an explicit value wins.
        config(['session.secure' => false]);
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK]);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home', [
            'Origin' => 'http://'.TestNetwork::LOOPBACK,
            'X-Forwarded-For' => TestNetwork::public(9),
            'X-Forwarded-Proto' => 'https',
        ])->assertOk();

        $cookie = $this->sessionCookie($response);
        $this->assertNotNull($cookie);
        $this->assertFalse($cookie->isSecure(), 'an explicit SESSION_SECURE_COOKIE=false must keep the cookie insecure');
    }

    public function test_the_panel_trusts_the_proto_header_only_from_loopback(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')->assertOk();

        $this->assertSame(
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
            SymfonyRequest::getTrustedHeaderSet(),
        );
    }

    public function test_no_host_is_baked_into_the_client_area_build(): void
    {
        // The Client Area (src/frontend/client-area) reads the websocket host and
        // port from window.location (src/shared/realtime/echo-client.ts) unless a
        // VITE_WEBSOCKET_* is baked in at build time.
        $dockerfile = (string) file_get_contents(base_path('../../Dockerfile'));
        $start = (int) strpos($dockerfile, 'AS client-area');
        $end = (int) strpos($dockerfile, 'AS backend-deps');
        $stage = substr($dockerfile, $start, $end - $start);

        foreach (['VITE_API_URL', 'VITE_WEBSOCKET_HOST', 'VITE_WEBSOCKET_PORT', 'VITE_WEBSOCKET_PATH'] as $key) {
            $this->assertStringContainsString('test -z "${'.$key.':-}"', $stage);
            $this->assertStringNotContainsString($key.'=', $stage, "no build-time {$key} may be baked in");
        }
        $this->assertStringNotContainsString('ENV VITE_', $stage);
        $this->assertStringNotContainsString('ARG VITE_', $stage);
    }
}
