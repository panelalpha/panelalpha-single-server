<?php

namespace App\Support;

/**
 * The signal sets `users.new_device_detection` accepts; the old panel's enum
 * values (packages/api/database/migrations/2014_10_12_000000_create_users_table
 * .php), which the CA sends verbatim.
 */
final class DeviceDetection
{
    /** @var list<string> */
    public const SIGNALS = [
        'ip, device, browser',
        'ip, device',
        'ip, browser',
        'device, browser',
        'ip',
        'device',
        'browser',
    ];

    public const DEFAULT = 'ip, device, browser';

    /**
     * The signals of a stored set: `ip`, `device` and/or `browser`. An unset
     * (or unknown) value is the default, as the old enum column's default
     * was, and what `/home` shows the user (`HomePayload`).
     *
     * @return list<'ip'|'device'|'browser'>
     */
    public static function signals(?string $value): array
    {
        $set = $value !== null && in_array($value, self::SIGNALS, true) ? $value : self::DEFAULT;

        return array_values(array_filter(
            ['ip', 'device', 'browser'],
            static fn (string $signal): bool => in_array($signal, explode(', ', $set), true),
        ));
    }
}
