<?php

namespace PanelAlpha\ApiKeys;

use Illuminate\Support\Carbon;

/**
 * A key's lifetime as a client gives it: a number and a unit, `30m`, `12h`,
 * `90d`, `2w` (`s`, `m`, `h`, `d`, `w`).
 */
final class ExpiresIn
{
    public const string PATTERN = '/^([1-9][0-9]*)\s*([smhdw])$/i';

    /** The validation rule of a lifetime. */
    public const string RULE = 'regex:/^[1-9][0-9]*\s*[smhdw]$/i';

    /** The latest expiry a key may get: past the year 9999 the stored date can no longer be read back. */
    public const string LATEST = '9999-12-31 23:59:59';

    public const string TOO_LONG = 'The lifetime must end before the year 10000; leave it out for a token that never expires.';

    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, trim($value)) === 1;
    }

    /**
     * The validation rule of a lifetime that ends too late to be stored: a key
     * whose expiry is written as a date Carbon cannot parse breaks every read
     * of the owner's keys, its revocation included.
     *
     * @return \Closure(string, mixed, \Closure(string): mixed): void
     */
    public static function notTooLong(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && self::isValid($value) && self::seconds($value) === null) {
                $fail(self::TOO_LONG);
            }
        };
    }

    /**
     * When a key made now with this lifetime expires; null for none.
     *
     * @throws \InvalidArgumentException for a lifetime that ends after {@see LATEST} ({@see notTooLong()} refuses it first)
     */
    public static function at(?string $value): ?Carbon
    {
        if ($value === null || ! self::isValid($value)) {
            return null;
        }
        $seconds = self::seconds($value);
        if ($seconds === null) {
            throw new \InvalidArgumentException(self::TOO_LONG);
        }

        return Carbon::now()->addSeconds($seconds);
    }

    /**
     * The lifetime in seconds; null when it ends after {@see LATEST}. Compared
     * in seconds before any date is built: a huge amount overflows the date
     * arithmetic itself.
     */
    private static function seconds(string $value): ?int
    {
        if (preg_match(self::PATTERN, trim($value), $match) !== 1) {
            return null;
        }
        $unit = match (strtolower($match[2])) {
            's' => 1,
            'm' => 60,
            'h' => 3600,
            'w' => 604800,
            default => 86400,
        };
        // Divided, not multiplied: the amount times its unit can overflow an integer.
        $most = intdiv(Carbon::parse(self::LATEST)->getTimestamp() - Carbon::now()->getTimestamp(), $unit);
        $amount = (int) $match[1];

        return $amount <= $most ? $amount * $unit : null;
    }
}
