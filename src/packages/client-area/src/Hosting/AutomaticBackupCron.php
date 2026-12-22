<?php

namespace PanelAlpha\ClientArea\Hosting;

use Cron\CronExpression;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Support\CronSchedule;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The Engine's UTC cron of an automatic-backup schedule and the old frequency
 * words (`daily`, `weekly`, `monthly`, `custom`) the Client Area's dialog
 * sends and reads.
 */
final class AutomaticBackupCron
{
    /** Old `api/custom_validation.invalid_frequency_settings` text. */
    public const INVALID_FREQUENCY = 'The automatic backup frequency settings are invalid.';

    /** Cron runs a day-of-month only in months that have it: the 29th to 31st skip the shorter months. */
    public const MONTH_DAY_OVER_28 = 'A monthly automatic backup runs on a day from 1 to 28, so that it runs every month. Choose a day from 1 to 28.';

    /** The last day a monthly automatic backup may run on. */
    private const int MAX_MONTH_DAY = 28;

    /**
     * The cron of a schedule the dialog sends, refused when it is not one or
     * never runs ({@see CronSchedule}): the Engine would fail on it.
     *
     * @param  array<string, mixed>  $params  validated AutomaticBackupRequest
     *
     * @throws ValidationException
     */
    public static function fromRequest(string $frequency, array $params): string
    {
        $cron = self::cronFor($frequency, $params);
        if ($cron === null || ! CronSchedule::runs($cron)) {
            throw ValidationException::withMessages([self::INVALID_FREQUENCY]);
        }
        $parts = (new CronExpression($cron))->getParts();
        // A schedule given only as `cron_frequency` must be the frequency it is sent with.
        if ($frequency !== 'custom' && self::frequencyOf($parts) !== $frequency) {
            throw ValidationException::withMessages([self::INVALID_FREQUENCY]);
        }
        if ($frequency === 'monthly' && (int) $parts[2] > self::MAX_MONTH_DAY) {
            throw ValidationException::withMessages(['cron_day_of_month' => [self::MONTH_DAY_OVER_28]]);
        }

        return $cron;
    }

    /**
     * The old frequency word from the cron fields: a wildcard day-of-month and
     * day-of-week is daily, a set day-of-week is weekly, a set day-of-month is
     * monthly. Only a cron at one minute of one hour with at most one single
     * day set can be built again by the PUT; anything else (an hourly cron, a
     * weekday range) is custom.
     *
     * @param  array<int|string, string>  $parts  cron parts (`minute hour dom month dow`)
     */
    public static function frequencyOf(array $parts): string
    {
        $minute = $parts[0] ?? '*';
        $hour = $parts[1] ?? '*';
        $dayOfMonth = $parts[2] ?? '*';
        $month = $parts[3] ?? '*';
        $dayOfWeek = $parts[4] ?? '*';

        if (! ctype_digit($minute) || ! ctype_digit($hour) || $month !== '*') {
            return 'custom';
        }

        if ($dayOfWeek !== '*' && $dayOfMonth === '*' && ctype_digit($dayOfWeek)) {
            return 'weekly';
        }
        if ($dayOfMonth !== '*' && $dayOfWeek === '*' && ctype_digit($dayOfMonth)) {
            return 'monthly';
        }
        if ($dayOfMonth === '*' && $dayOfWeek === '*') {
            return 'daily';
        }

        return 'custom';
    }

    /**
     * The Engine cron for an old frequency. The CA's `cron_hour`/`cron_minute`
     * are UTC (the modal converts for display), so they go in directly.
     *
     * @param  array<string, mixed>  $params
     */
    private static function cronFor(string $frequency, array $params): ?string
    {
        // A caller may send the schedule as `cron_frequency` alone (the GET's own field).
        $cron = Payload::nullableString($params['cron_frequency'] ?? null);
        if ($frequency !== 'custom' && $cron !== null && trim($cron) !== '' && ! self::sendsCronFields($params)) {
            return trim($cron);
        }

        $minute = self::cronPart($params['cron_minute'] ?? null, '0');
        $hour = self::cronPart($params['cron_hour'] ?? null, '0');

        return match ($frequency) {
            'daily' => "{$minute} {$hour} * * *",
            'weekly' => "{$minute} {$hour} * * ".self::cronPart($params['cron_day_of_week'] ?? null, '0'),
            'monthly' => "{$minute} {$hour} ".self::cronPart($params['cron_day_of_month'] ?? null, '1').' * *',
            'custom' => Payload::nullableString($params['cron_frequency'] ?? null),
            default => null,
        };
    }

    /**
     * Whether any of the schedule's own fields is sent: they win over a `cron_frequency` sent beside them, which the
     * Client Area's dialog sends unchanged from the GET.
     *
     * @param  array<string, mixed>  $params
     */
    private static function sendsCronFields(array $params): bool
    {
        foreach (['cron_minute', 'cron_hour', 'cron_day_of_month', 'cron_day_of_week'] as $field) {
            if (($params[$field] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A cron field as a decimal string, or the fallback when absent.
     */
    private static function cronPart(mixed $value, string $fallback): string
    {
        $int = Payload::int($value);

        return $int === null ? $fallback : (string) $int;
    }
}
