<?php

namespace PanelAlpha\ClientArea\Hosting;

use ErrorException;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The real resolver: A records (IPv4) plus AAAA records (IPv6), so the guard
 * can reject a name that only resolves to a blocked IPv6 address.
 */
final class DnsHostResolver implements HostResolver
{
    private const int AAAA_ATTEMPTS = 2;

    private const int AAAA_RETRY_MICROSECONDS = 200_000;

    public function addresses(string $host): array
    {
        $addresses = [];

        $a = gethostbynamel($host);
        if (is_array($a)) {
            $addresses = array_merge($addresses, $a);
        }

        $records = $this->aaaaRecords($host);
        if ($records === null) {
            // An unanswered AAAA lookup could hide a blocked address, so the
            // name counts as one that does not resolve.
            return [];
        }

        foreach (array_keys($records) as $key) {
            $ipv6 = Payload::nullableString(Payload::object($records[$key])['ipv6'] ?? null);
            if ($ipv6 !== null) {
                $addresses[] = $ipv6;
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * The AAAA records, or null when the resolver gave no answer twice. A
     * resolver hiccup is a PHP warning, which the framework throws.
     *
     * @return array<mixed>|null
     */
    private function aaaaRecords(string $host): ?array
    {
        for ($attempt = 1; $attempt <= self::AAAA_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                Sleep::usleep(self::AAAA_RETRY_MICROSECONDS);
            }
            try {
                $records = dns_get_record($host, DNS_AAAA);
            } catch (ErrorException) {
                $records = false;
            }
            if (is_array($records)) {
                return $records;
            }
        }

        return null;
    }
}
