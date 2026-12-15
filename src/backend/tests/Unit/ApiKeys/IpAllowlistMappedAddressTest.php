<?php

namespace Tests\Unit\ApiKeys;

use PanelAlpha\ApiKeys\IpAllowlist;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * {@see IpAllowlist} and IPv4-mapped IPv6 addresses (`::ffff:a.b.c.d`): the
 * caller of an IPv4 connection is matched by its IPv4 address, so a mapped
 * entry is read as the IPv4 address (or range) it stands for.
 */
class IpAllowlistMappedAddressTest extends TestCase
{
    public function test_a_mapped_entry_is_read_as_its_ipv4_address_or_range(): void
    {
        $ip = TestNetwork::public(84);
        $packed = (string) inet_pton($ip);
        $hex = '::ffff:'.bin2hex(substr($packed, 0, 2)).':'.bin2hex(substr($packed, 2, 2));
        $network = substr(TestNetwork::public(1), 0, (int) strrpos(TestNetwork::public(1), '.')).'.0';

        $this->assertSame([$ip], IpAllowlist::parse(['::ffff:'.$ip]));
        $this->assertSame([$ip], IpAllowlist::parse('::FFFF:'.$ip));
        // The hex form is the same address, so it is a repeat.
        $this->assertSame([$ip], IpAllowlist::parse(['::ffff:'.$ip, $hex]));
        $this->assertSame([$network.'/24'], IpAllowlist::parse(['::ffff:'.$network.'/120']));
        // A plain IPv6 address and an IPv6 range under /96 stay as typed.
        $this->assertSame(['2001:db8::1', '::ffff:'.$network.'/64'], IpAllowlist::parse(['2001:db8::1', '::ffff:'.$network.'/64']));
    }

    public function test_a_key_limited_to_a_mapped_address_lets_that_ipv4_caller_in(): void
    {
        $ip = TestNetwork::public(84);

        // Stored before it was read as IPv4: the list as the key holds it.
        $this->assertTrue(IpAllowlist::allows($ip, ['::ffff:'.$ip]));
        $this->assertFalse(IpAllowlist::allows(TestNetwork::public(85), ['::ffff:'.$ip]));
        // A caller seen in the mapped form matches the IPv4 entry too.
        $this->assertTrue(IpAllowlist::allows('::ffff:'.$ip, [$ip]));
        $this->assertSame([], IpAllowlist::invalid(IpAllowlist::parse(['::ffff:'.$ip])));
    }
}
