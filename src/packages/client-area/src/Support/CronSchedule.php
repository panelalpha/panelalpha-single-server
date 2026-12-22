<?php

namespace PanelAlpha\ClientArea\Support;

use Cron\CronExpression;
use Throwable;

/**
 * Whether a five-field cron expression can run. `CronExpression::isValidExpression()`
 * passes some fields the library then fails on with an error: a range that
 * runs backwards (`5-2`, `23-1`, `5-2/1`), a step that is not one whole number
 * above 0 (`1-5/2/3`, `1-5/-2`) and a month name before a step (`JAN-MAR/2`).
 * It also passes a schedule with no next run (31 February).
 */
final class CronSchedule
{
    public const array FIELDS = ['minute', 'hour', 'day_of_month', 'month', 'day_of_week'];

    public const string REVERSED_RANGE = 'This range starts after it ends. Put the lower value first, for example 2-5.';

    public const string MALFORMED_STEP = 'A step is one whole number above 0, for example */5 or 1-10/2.';

    public const string NAMED_MONTH_STEP = 'A month range with a step needs numbers, for example 1-3/2.';

    /** The names cron takes for a month or a weekday. */
    private const array NAMES = [
        'month' => ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12],
        'day_of_week' => ['SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6],
    ];

    public static function runs(string $expression): bool
    {
        if (! CronExpression::isValidExpression($expression) || self::hasFieldError($expression)) {
            return false;
        }

        try {
            (new CronExpression($expression))->getNextRunDate('now', 0, false, 'UTC');
        } catch (Throwable) {
            // The library fails on what it cannot read with a PHP warning, too.
            return false;
        }

        return true;
    }

    /**
     * Why the library cannot read a field it calls valid; null when it can.
     *
     * @param  string  $field  one of {@see self::FIELDS}
     */
    public static function fieldError(string $field, string $value): ?string
    {
        foreach (explode(',', $value) as $item) {
            $parts = explode('/', $item, 2);
            $error = match (true) {
                isset($parts[1]) && ! self::isStep($parts[1]) => self::MALFORMED_STEP,
                self::isReversedRange($field, $parts[0]) => self::REVERSED_RANGE,
                // crond refuses it. A weekday name before a step (MON-FRI/2) is taken by crond.
                $field === 'month' && isset($parts[1]) && preg_match('/[a-z]/i', $parts[0]) === 1 => self::NAMED_MONTH_STEP,
                default => null,
            };
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private static function hasFieldError(string $expression): bool
    {
        $values = preg_split('/\s+/', trim($expression)) ?: [];
        if (count($values) !== count(self::FIELDS)) {
            return false;
        }

        foreach (array_combine(self::FIELDS, $values) as $field => $value) {
            if (self::fieldError($field, $value) !== null) {
                return true;
            }
        }

        return false;
    }

    private static function isStep(string $step): bool
    {
        return ctype_digit($step) && ltrim($step, '0') !== '';
    }

    private static function isReversedRange(string $field, string $range): bool
    {
        if (substr_count($range, '-') !== 1) {
            return false;
        }
        [$start, $end] = array_map(static fn (string $side): ?int => self::number($field, $side), explode('-', $range));
        // Weekday 0 and 7 are both Sunday: 7-1 starts on it, 5-0 ends on it.
        if ($field === 'day_of_week') {
            $start = $start === 7 ? 0 : $start;
            $end = $end === 0 ? 7 : $end;
        }

        return $start !== null && $end !== null && $start > $end;
    }

    private static function number(string $field, string $value): ?int
    {
        $value = strtoupper(trim($value));
        if (ctype_digit($value)) {
            return (int) $value;
        }

        return self::NAMES[$field][$value] ?? null;
    }
}
