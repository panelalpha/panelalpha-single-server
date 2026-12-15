<?php

namespace PanelAlpha\ApiKeys;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * An IP allowlist of API keys: IPv4 and IPv6 addresses and CIDR ranges, at
 * most {@see self::MAX_ENTRIES}; an empty list allows any address. The one
 * place that reads, checks and matches one, for an application-wide list (a
 * setting, one entry per line) and a key's own (`ApiKey::$allowed_ips`).
 *
 * An entry is valid when Symfony's {@see IpUtils::checkIp()} – which matches
 * the caller – accepts it for its own address: a valid address, and for a
 * range a prefix length the address family has (`/0`–`/32`, `/0`–`/128`).
 */
final class IpAllowlist
{
    public const int MAX_ENTRIES = 100;

    /**
     * The entries of a list as an admin typed it (newline or comma separated)
     * or as stored (a list of strings): trimmed, lower-cased, empty ones and
     * repeats dropped, in their order. Anything else is no entry.
     *
     * @return list<string>
     */
    public static function parse(mixed $value): array
    {
        if (is_string($value)) {
            $split = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
            $value = $split === false ? [] : $split;
        }
        if (! is_array($value)) {
            return [];
        }

        $entries = [];
        foreach ($value as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            $entry = self::unmapped(strtolower(trim($entry)));
            if ($entry !== '' && ! in_array($entry, $entries, true)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * The entries that are no IP address or CIDR range.
     *
     * @param  list<string>  $entries
     * @return list<string>
     */
    public static function invalid(array $entries): array
    {
        return array_values(array_filter($entries, static fn (string $entry): bool => ! self::isEntry($entry)));
    }

    /**
     * The prefix length is plain digits (`IpUtils` would read `-0` or `8.5`
     * as a number).
     */
    public static function isEntry(string $entry): bool
    {
        $parts = explode('/', $entry, 2);
        $address = $parts[0];
        $bits = $parts[1] ?? null;
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($bits !== null) {
            $max = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32 : 128;
            if (preg_match('/^(0|[1-9][0-9]{0,2})$/', $bits) !== 1 || (int) $bits > $max) {
                return false;
            }
        }

        return IpUtils::checkIp($address, $entry);
    }

    /**
     * Whether the address may call: any address when the list is empty, else
     * one the list names or holds in a range. An unknown address is refused
     * by a list, and an entry that is not valid matches nothing.
     *
     * @param  list<string>  $entries
     */
    public static function allows(?string $ip, array $entries): bool
    {
        if ($entries === []) {
            return true;
        }

        $valid = array_values(array_filter(array_map(self::unmapped(...), $entries), self::isEntry(...)));

        return $ip !== null && $ip !== '' && $valid !== [] && IpUtils::checkIp(self::unmapped($ip), $valid);
    }

    /**
     * An IPv4-mapped IPv6 address (`::ffff:192.0.2.1`, also as hex) as the
     * IPv4 address it stands for, and such a range from `/96` up as the IPv4
     * range; anything else as it is. The caller's address is matched in its
     * IPv4 form, so a mapped entry must be too.
     */
    private static function unmapped(string $entry): string
    {
        $parts = explode('/', $entry, 2);
        if (! str_contains($parts[0], ':') || ! str_contains($parts[0], 'ffff')) {
            return $entry;
        }
        $packed = @inet_pton($parts[0]);
        if ($packed === false || strlen($packed) !== 16 || ! str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return $entry;
        }
        $ipv4 = inet_ntop(substr($packed, 12));
        if ($ipv4 === false) {
            return $entry;
        }
        if (! isset($parts[1])) {
            return $ipv4;
        }
        // Only a plain prefix of 96 to 128 bits is an IPv4 range; any other is left to be refused or matched as typed.
        if (preg_match('/^(9[6-9]|1[01][0-9]|12[0-8])$/', $parts[1]) !== 1) {
            return $entry;
        }

        return $ipv4.'/'.((int) $parts[1] - 96);
    }

    /**
     * A list as a setting stores it: one entry per line.
     *
     * @param  list<string>  $entries
     */
    public static function toText(array $entries): string
    {
        return implode("\n", $entries);
    }
}
