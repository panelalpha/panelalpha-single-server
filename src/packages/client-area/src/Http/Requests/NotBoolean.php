<?php

namespace PanelAlpha\ClientArea\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Laravel's `integer` rule takes JSON `true` as 1; a field that holds a
 * number refuses a boolean with this rule placed before `integer`.
 */
final class NotBoolean implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_bool($value)) {
            $fail('The :attribute field must be an integer.');
        }
    }
}
