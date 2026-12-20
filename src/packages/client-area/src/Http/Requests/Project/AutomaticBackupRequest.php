<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /projects/{application}/wordpress/automatic-backup – the old
 * `Requests/User/Instance/Wordpress/AutomaticBackupController::update` rules.
 * The CA sends the old frequency word plus the cron fields in UTC; the service
 * maps them onto the Engine's `backup-schedule`.
 *
 * The GET answers the schedule's own cron parts, so a day the schedule does
 * not set is `*` (`cron_day_of_month` of a daily or weekly one,
 * `cron_day_of_week` of a daily or monthly one). The same object must save
 * again, so a day field takes `*` or its number; `*` is read as unset (the
 * service's fallback, as the old CA sent `0`/`1` for `*`). With `custom` the
 * cron is `cron_frequency` and with `never` there is none, so the four fields
 * are left out there: the GET may answer any cron part in them (`*\/15`).
 * `rotation` takes only the GET's null.
 */
final class AutomaticBackupRequest extends FormRequest
{
    /** The cron fields count for `daily`, `weekly` and `monthly` only. */
    private const array SCHEDULED_ONLY = ['exclude_if:frequency,custom', 'exclude_if:frequency,never'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'frequency' => ['required', 'string', 'in:never,daily,weekly,monthly,custom'],
            'cron_frequency' => ['nullable', 'string', 'max:255'],
            'cron_hour' => [...self::SCHEDULED_ONLY, 'nullable', self::notBoolean(), 'integer', 'min:0', 'max:23'],
            'cron_minute' => [...self::SCHEDULED_ONLY, 'nullable', self::notBoolean(), 'integer', 'min:0', 'max:59'],
            'cron_day_of_month' => [...self::SCHEDULED_ONLY, 'nullable', self::day(1, 31)],
            'cron_day_of_week' => [...self::SCHEDULED_ONLY, 'nullable', self::day(0, 6)],
            // The GET answers `rotation: null` and the same object saves again,
            // but a value is refused: how many automatic backups are kept is the
            // plan's or the backup container's limit, not a project setting.
            'rotation' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rotation.prohibited' => 'How many automatic backups are kept is set by the plan, not per project.',
        ];
    }

    /**
     * The `integer` rule takes JSON `true` as 1, and the schedule would then
     * silently run at the fallback time: a boolean is no cron field.
     */
    private static function notBoolean(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_bool($value)) {
                $fail(__('validation.integer', ['attribute' => str_replace('_', ' ', $attribute)]));
            }
        };
    }

    /**
     * A day field: `*` (unset, as the GET answers it) or an integer in the
     * range ({@see notBoolean()}).
     */
    private static function day(int $min, int $max): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail) use ($min, $max): void {
            if ($value === '*') {
                return;
            }
            $int = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT);
            if ($int === false) {
                $fail(__('validation.integer', ['attribute' => str_replace('_', ' ', $attribute)]));

                return;
            }
            if ($int < $min || $int > $max) {
                $fail(__('validation.between.numeric', ['attribute' => str_replace('_', ' ', $attribute), 'min' => $min, 'max' => $max]));
            }
        };
    }
}
