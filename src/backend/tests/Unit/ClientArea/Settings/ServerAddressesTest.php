<?php

namespace Tests\Unit\ClientArea\Settings;

use PanelAlpha\ClientArea\Settings\ServerAddresses;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

class ServerAddressesTest extends TestCase
{
    public function test_the_engines_default_addresses_and_both_sides_of_its_nat_map_are_the_servers(): void
    {
        $known = ServerAddresses::fromSystemInfo([
            'default_ipv4' => TestNetwork::private(5),
            'default_ipv6' => '2001:db8::5',
            'ipv4_nat_maps' => [['id' => 1, 'local_ip' => TestNetwork::private(5), 'public_ip' => TestNetwork::public(10)]],
        ]);

        $this->assertTrue(ServerAddresses::contains($known, TestNetwork::public(10)));
        $this->assertTrue(ServerAddresses::contains($known, TestNetwork::private(5)));
        $this->assertTrue(ServerAddresses::contains($known, '[2001:db8:0::5]'));
        $this->assertFalse(ServerAddresses::contains($known, TestNetwork::LOOPBACK));
        $this->assertFalse(ServerAddresses::contains($known, 'server.example.net'));
    }

    public function test_an_engine_without_addresses_knows_none(): void
    {
        $this->assertSame([], ServerAddresses::fromSystemInfo(['default_ipv4' => null, 'default_ipv6' => '']));
    }
}
