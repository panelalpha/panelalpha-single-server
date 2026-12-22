<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Cron\CronExpression;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use PanelAlpha\ClientArea\Support\CronSchedule;

/**
 * POST /server-accounts/{id}/cron-jobs and PUT .../{line} – the old
 * CronJobStoreRequest. Each schedule field is a single-line cron expression
 * fragment (the Engine validates the grammar).
 *
 * `service`: on a container project the Engine runs a job in one Compose
 * service and requires its name; on PHP hosting it refuses one.
 * The panel checks only the name's shape and leaves that choice to the Engine
 * (`ValidatesCronJobFields`), so a project's kind is never decided twice.
 */
final class CronJobRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $oneLine = ['required', 'string', 'not_regex:/[\r\n\x00]/', 'max:255'];

        return [
            'command' => ['required', 'string', 'not_regex:/[\r\n\x00]/'],
            // Engine `ContainerOperations::SERVICE_NAME`.
            'service' => ['nullable', 'string', 'max:63', 'regex:/^[a-zA-Z0-9_][a-zA-Z0-9_-]*\z/'],
            'minute' => $oneLine,
            'hour' => $oneLine,
            'day_of_month' => $oneLine,
            'month' => $oneLine,
            'day_of_week' => $oneLine,
        ];
    }

    /**
     * The Engine checks each field alone, so a day no chosen month has (31 February) would be stored and never run.
     * An expression this check cannot read is left to the Engine; a range it fails on with an error is refused on its
     * field first.
     *
     * @return list<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $values = array_map(fn (string $field): string => $this->string($field)->trim()->value(), array_combine(CronSchedule::FIELDS, CronSchedule::FIELDS));
            foreach ($values as $field => $value) {
                $error = CronSchedule::fieldError($field, $value);
                if ($error !== null) {
                    $validator->errors()->add($field, $error);
                }
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $expression = implode(' ', $values);
            if (! CronExpression::isValidExpression($expression)) {
                return;
            }
            try {
                (new CronExpression($expression))->getNextRunDate('now', 0, false, 'UTC');
            } catch (\RuntimeException) {
                $validator->errors()->add('day_of_month', 'This schedule never runs: none of the chosen months has that day of the month.');
            } catch (\Throwable) {
                return;
            }
        }];
    }
}
