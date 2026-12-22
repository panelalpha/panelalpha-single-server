<?php

namespace PanelAlpha\ClientArea\Settings;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * The IP addresses a server answers on, as its Engine reports them: the default IPv4 and IPv6 and both sides of
 * the IPv4 NAT map. An address written another way (`[::1]`, `::0:1`) is the same address.
 */
final class ServerAddresses
{
    /**
     * @param  array<string, mixed>  $systemInfo  the Engine's `system/info`
     * @return list<string>
     */
    public static function fromSystemInfo(array $systemInfo): array
    {
        $addresses = [
            Payload::nullableString($systemInfo['default_ipv4'] ?? null),
            Payload::nullableString($systemInfo['default_ipv6'] ?? null),
        ];
        foreach (Payload::objects($systemInfo['ipv4_nat_maps'] ?? null) as $map) {
            $addresses[] = Payload::nullableString($map['public_ip'] ?? null);
            $addresses[] = Payload::nullableString($map['local_ip'] ?? null);
        }

        return array_values(array_filter($addresses, static fn (?string $address): bool => $address !== null && self::packed($address) !== null));
    }

    /**
     * @param  list<string>  $addresses
     */
    public static function contains(array $addresses, string $address): bool
    {
        $wanted = self::packed($address);
        if ($wanted === null) {
            return false;
        }
        foreach ($addresses as $known) {
            if (self::packed($known) === $wanted) {
                return true;
            }
        }

        return false;
    }

    private static function packed(?string $address): ?string
    {
        $address = trim((string) $address, '[] ');
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($address);

        return $packed === false ? null : $packed;
    }
}
