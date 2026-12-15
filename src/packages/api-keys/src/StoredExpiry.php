<?php

namespace PanelAlpha\ApiKeys;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A key's `expires_at`, cast as Laravel's `datetime` does, except that a stored
 * date Carbon cannot parse (past the year 9999, see {@see ExpiresIn::LATEST})
 * reads as null ("never expires") instead of breaking every read of the owner's keys.
 *
 * @implements CastsAttributes<Carbon|null, \DateTimeInterface|string|int|null>
 */
final class StoredExpiry implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return Carbon::createFromTimestamp((int) $value);
        }
        if (! is_string($value)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat($model->getDateFormat(), $value);

            return $date instanceof Carbon ? $date : Carbon::parse($value);
        } catch (\InvalidArgumentException) {
            try {
                return Carbon::parse($value);
            } catch (\InvalidArgumentException) {
                return null;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $stored = $model->fromDateTime($value);

        return is_string($stored) ? $stored : null;
    }
}
