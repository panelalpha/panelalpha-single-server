<?php

namespace Tests\Feature\ClientArea\Hosting;

use PanelAlpha\ClientArea\Hosting\DomainProbe;
use PanelAlpha\ClientArea\Hosting\PinnedProbe;
use PanelAlpha\ClientArea\Hosting\SslProbe;
use Tests\TestCase;

/**
 * The controller binds the panel-side probes as singletons (certificates come from the
 * Engine's `ssl-check`; the reachability probe is panel code). No socket is opened.
 */
final class ProbeBindingTest extends TestCase
{
    public function test_the_controller_binds_the_pinned_probe_to_the_ssl_probe(): void
    {
        $this->assertInstanceOf(SslProbe::class, app(PinnedProbe::class));
        $this->assertSame(app(PinnedProbe::class), app(PinnedProbe::class));
    }

    public function test_no_panel_side_tls_socket_is_left(): void
    {
        // Certificates come from the Engine's installed-ssl-cert verdict; the
        // panel opens no TLS handshake of its own.
        $this->assertFileDoesNotExist(base_path('../packages/client-area-legacy/src/Hosting/TlsSocket.php'));
        $this->assertFileDoesNotExist(base_path('../packages/client-area-legacy/src/Hosting/StreamTlsSocket.php'));
        $this->assertFileDoesNotExist(base_path('../packages/client-area/src/Hosting/TlsSocket.php'));
        $this->assertFileDoesNotExist(base_path('../packages/client-area/src/Hosting/StreamTlsSocket.php'));
        $this->assertFalse(method_exists(SslProbe::class, 'certificate'));
    }

    public function test_the_controller_binds_the_domain_probe_as_a_singleton(): void
    {
        $this->assertSame(app(DomainProbe::class), app(DomainProbe::class));
    }
}
