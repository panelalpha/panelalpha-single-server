<?php

namespace Tests\Unit\ApiKeys;

use PanelAlpha\ApiKeys\IpAllowlist;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * {@see IpAllowlist}: the API keys' IP allowlists read as typed or stored,
 * checked entry by entry, matched with Symfony's `IpUtils`, and written one
 * entry per line. IPv6 entries are RFC 3849 documentation addresses.
 */
class IpAllowlistTest extends TestCase
{
    public function test_a_typed_list_is_split_on_lines_commas_and_spaces_trimmed_lowered_and_deduplicated(): void
    {
        $typed = TestNetwork::public(10)."\r\n  ".TestNetwork::net('PUBLIC_2').", ,2001:DB8::1\n\n".TestNetwork::public(10).' 2001:db8::1';

        $this->assertSame([TestNetwork::public(10), TestNetwork::net('PUBLIC_2'), '2001:db8::1'], IpAllowlist::parse($typed));
    }

    public function test_a_stored_list_keeps_its_strings_and_drops_anything_else(): void
    {
        $this->assertSame([TestNetwork::public(10), '2001:db8::/32'], IpAllowlist::parse([' '.TestNetwork::public(10).' ', 7, null, '', '2001:DB8::/32', ['nested']]));
        $this->assertSame([], IpAllowlist::parse(null));
        $this->assertSame([], IpAllowlist::parse(''));
        $this->assertSame([], IpAllowlist::parse(42));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function entries(): array
    {
        return [
            'an IPv4 address' => [TestNetwork::public(10), true],
            'an IPv4 range' => [TestNetwork::net('PUBLIC'), true],
            'an IPv4 range from a host address' => [TestNetwork::public(10).'/24', true],
            'every IPv4 address' => [TestNetwork::ANY_CIDR, true],
            'one IPv4 address as a range' => [TestNetwork::public(10).'/32', true],
            'an IPv6 address' => ['2001:db8::1', true],
            'an IPv6 range' => ['2001:db8::/32', true],
            'every IPv6 address' => ['::/0', true],
            'one IPv6 address as a range' => ['2001:db8::1/128', true],
            'an IPv4 prefix too long' => [TestNetwork::public(10).'/33', false],
            'an IPv6 prefix too long' => ['2001:db8::/129', false],
            'a negative zero prefix' => [TestNetwork::public(10).'/-0', false],
            'a fractional prefix' => [TestNetwork::public(10).'/8.5', false],
            'a padded prefix' => [TestNetwork::public(10).'/08', false],
            'an empty prefix' => [TestNetwork::public(10).'/', false],
            'a prefix that is no number' => [TestNetwork::public(10).'/abc', false],
            'a host name' => ['example.com', false],
            'an address out of range' => ['203.0.113.256', false],
            'a range without an address' => ['/24', false],
            'two slashes' => [TestNetwork::net('PUBLIC').'/8', false],
        ];
    }

    #[DataProvider('entries')]
    public function test_an_entry_is_an_address_or_a_range_its_family_has(string $entry, bool $valid): void
    {
        $this->assertSame($valid, IpAllowlist::isEntry($entry));
        $this->assertSame($valid ? [] : [$entry], IpAllowlist::invalid([$entry]));
    }

    public function test_the_invalid_entries_are_listed_in_order(): void
    {
        $this->assertSame(['nope', '2001:db8::/200'], IpAllowlist::invalid(['nope', TestNetwork::public(10), '2001:db8::/200', '::1']));
    }

    public function test_an_empty_list_allows_any_address_even_an_unknown_one(): void
    {
        $this->assertTrue(IpAllowlist::allows(TestNetwork::public(10), []));
        $this->assertTrue(IpAllowlist::allows(null, []));
    }

    public function test_a_list_allows_the_addresses_it_names_or_holds_in_a_range(): void
    {
        $list = [TestNetwork::public2(5), TestNetwork::net('PUBLIC'), '2001:db8:1::/48', '2001:db8::7'];

        $this->assertTrue(IpAllowlist::allows(TestNetwork::public(200), $list));
        $this->assertTrue(IpAllowlist::allows(TestNetwork::public2(5), $list));
        $this->assertFalse(IpAllowlist::allows(TestNetwork::public2(6), $list));
        $this->assertTrue(IpAllowlist::allows('2001:db8:1::abcd', $list));
        $this->assertTrue(IpAllowlist::allows('2001:db8::7', $list));
        $this->assertFalse(IpAllowlist::allows('2001:db8:2::1', $list));
        $this->assertFalse(IpAllowlist::allows(TestNetwork::LOOPBACK, $list));
    }

    public function test_a_list_refuses_an_unknown_address_and_an_invalid_entry_matches_nothing(): void
    {
        $this->assertFalse(IpAllowlist::allows(null, [TestNetwork::ANY_CIDR]));
        $this->assertFalse(IpAllowlist::allows('', [TestNetwork::ANY_CIDR]));
        // `-0` would read as "every address" to IpUtils.
        $this->assertFalse(IpAllowlist::allows(TestNetwork::public(10), [TestNetwork::public2(1).'/-0']));
        $this->assertFalse(IpAllowlist::allows(TestNetwork::public(10), ['nope']));
        $this->assertTrue(IpAllowlist::allows(TestNetwork::public(10), ['nope', TestNetwork::public(10)]));
    }

    public function test_a_list_is_written_one_entry_per_line_and_read_back(): void
    {
        $list = [TestNetwork::public(10), '2001:db8::/32'];
        $text = IpAllowlist::toText($list);

        $this->assertSame(TestNetwork::public(10)."\n2001:db8::/32", $text);
        $this->assertSame($list, IpAllowlist::parse($text));
        $this->assertSame('', IpAllowlist::toText([]));
        $this->assertSame(100, IpAllowlist::MAX_ENTRIES);
    }
}
