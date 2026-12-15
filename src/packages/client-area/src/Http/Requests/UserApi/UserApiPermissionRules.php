<?php

namespace PanelAlpha\ClientArea\Http\Requests\UserApi;

use Closure;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The rules of a user token's `permissions`: null (every operation or tool),
 * or a list of names the user's catalogue offers.
 */
final class UserApiPermissionRules
{
    /**
     * @param  list<string>  $known  the catalogue's names for the token's kind
     * @return array<string, mixed>
     */
    public static function rules(string $presence, array $known): array
    {
        return [
            'permissions' => [$presence, 'nullable', 'array', 'max:2000', static function (string $attribute, mixed $value, Closure $fail) use ($known): void {
                $unknown = array_values(array_diff(Payload::strings($value), $known));
                if ($unknown !== []) {
                    $fail('No such operation for your token: '.implode(', ', array_slice($unknown, 0, 10)).(count($unknown) > 10 ? ', …' : '').'.');
                }
            }],
            'permissions.*' => ['string', 'distinct', 'max:512'],
        ];
    }

    /**
     * @return list<string>|null
     */
    public static function value(mixed $permissions): ?array
    {
        return is_array($permissions) ? Payload::strings($permissions) : null;
    }
}
