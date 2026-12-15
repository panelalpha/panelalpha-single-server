<?php

namespace PanelAlpha\ClientArea\Http\Requests;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Refuses a field the rules do not name (422, one error per field), where a
 * field left out means "no limit": a token's `permissions`, `projects` or
 * `expires_in`, an allowlist, a share's role. Laravel's `validated()` drops an
 * unknown field without a word, so a misspelled limit would give a token with none.
 *
 * A field is known when a rule names it or one of its children. Its own
 * fields are checked only where the rules name some of them: an object the
 * rules take as a whole (`config`) keeps whatever it holds. Laravel expands
 * `items.*.role` over the input before the check, so list items are held to
 * their rules too. `_method` and `_token` are the framework's own.
 */
final class KnownFields
{
    /** @var list<string> */
    private const array FRAMEWORK = ['_method', '_token'];

    /**
     * The rules' validated fields of the request, an unknown field refused
     * with the rest: what `$request->validate($rules)` answers, closed.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @return array<string, mixed>
     */
    public static function validate(Request $request, array $rules, array $messages = []): array
    {
        /** @var array<string, mixed> $input */
        $input = $request->all();
        self::capLists($input, $rules);
        $validator = ValidatorFactory::make($input, $rules, $messages);
        self::guard($validator, $input);

        /** @var array<string, mixed> */
        return $validator->validate();
    }

    /**
     * Refuses a list longer than its rules' `max:` before any rule runs.
     * Laravel runs a `field.*` rule once per item and `distinct` compares
     * each item with every other one, so a huge list would hold a PHP worker
     * long before `max:` runs. Only the oversized lists are validated here,
     * with no item rules.
     *
     * @param  array<array-key, mixed>  $input
     * @param  array<array-key, mixed>  $rules  as written or as a validator holds them
     *
     * @throws ValidationException 422 on the list, Laravel's `max.array` message
     */
    public static function capLists(array $input, array $rules): void
    {
        $over = [];
        $overRules = [];
        foreach ($rules as $field => $fieldRules) {
            $field = (string) $field;
            if (str_contains($field, '*')) {
                continue;
            }
            $max = self::maxOf($fieldRules);
            $value = Arr::get($input, $field);
            if ($max !== null && is_array($value) && count($value) > $max) {
                Arr::set($over, $field, $value);
                $overRules[$field] = ['array', 'max:'.$max];
            }
        }
        if ($overRules !== []) {
            ValidatorFactory::make($over, $overRules)->validate();
        }
    }

    /**
     * The `max:` of a field's rules, when they also say `array`.
     */
    private static function maxOf(mixed $fieldRules): ?int
    {
        $list = is_string($fieldRules) ? explode('|', $fieldRules) : (is_array($fieldRules) ? $fieldRules : []);
        $max = null;
        $array = false;
        foreach ($list as $rule) {
            if (! is_string($rule)) {
                continue;
            }
            $array = $array || $rule === 'array';
            if (preg_match('/^max:(\d+)$/', $rule, $m) === 1) {
                $max = (int) $m[1];
            }
        }

        return $array ? $max : null;
    }

    /**
     * Adds the unknown fields of the input to the validator's errors once it
     * has run its rules.
     *
     * @param  array<array-key, mixed>  $input
     */
    public static function guard(Validator $validator, array $input): void
    {
        $validator->after(static function (Validator $validator) use ($input): void {
            $known = array_map('strval', array_keys($validator->getRules()));
            foreach (self::unknown($input, $known) as $field) {
                $validator->errors()->add($field, self::message($field, $known));
            }
        });
    }

    /**
     * The dotted paths of the input's fields no rule names.
     *
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $known  the rules' dotted keys, wildcards expanded
     * @return list<string>
     */
    public static function unknown(array $input, array $known, string $prefix = ''): array
    {
        $unknown = [];
        foreach (array_keys($input) as $key) {
            /** @var mixed $value */
            $value = $input[$key];
            $path = $prefix.(string) $key;
            if ($prefix === '' && in_array($path, self::FRAMEWORK, true)) {
                continue;
            }
            $named = in_array($path, $known, true);
            $children = self::hasChildren($path, $known);
            if (! $named && ! $children) {
                $unknown[] = $path;

                continue;
            }
            if ($children && is_array($value)) {
                array_push($unknown, ...self::unknown($value, $known, $path.'.'));
            }
        }

        return $unknown;
    }

    /**
     * @param  list<string>  $known
     */
    private static function hasChildren(string $path, array $known): bool
    {
        foreach ($known as $key) {
            if (str_starts_with($key, $path.'.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Names the fields of the same object, so a misspelling shows its right name.
     *
     * @param  list<string>  $known
     */
    private static function message(string $field, array $known): string
    {
        $dot = strrpos($field, '.');
        $parent = $dot === false ? '' : substr($field, 0, $dot + 1);
        $siblings = [];
        foreach ($known as $key) {
            if ($parent !== '' && ! str_starts_with($key, $parent)) {
                continue;
            }
            $name = explode('.', substr($key, strlen($parent)))[0];
            if ($name !== '' && ! ctype_digit($name)) {
                $siblings[$name] = true;
            }
        }
        $names = array_keys($siblings);

        return '`'.$field.'` is not a field of this request'
            .($names === [] ? '.' : '; it takes: '.implode(', ', $names).'.');
    }
}
