<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The `env_vars` map of a deploy, held to the Engine's own rule for it (`EnvVarKeys` and `EnvVarKeysNotReserved`
 * in the Engine). A deploy hands the map to the Engine only after it has answered the client, so the same names
 * are refused up front, as a field error.
 */
final class EnvVarNames implements ValidationRule
{
    /** The Engine's name pattern: letters, digits and underscores, starting with a letter or an underscore. */
    public const PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]{0,127}\z/';

    public const NOT_A_MAP = 'The env vars must be an object that maps each name to its value, such as {"APP_ENV": "production"}.';

    /**
     * What the Engine sets itself: where the application is published and probed, the image's own search path, and
     * its API access. Set by the account, they point the Engine at nothing or replace the image's PATH, and the
     * container restart-loops.
     */
    public const RESERVED = ['HOST', 'HOSTNAME', 'PORT', 'PATH', 'PANELALPHA_ENGINE_URL', 'PANELALPHA_ENGINE_TOKEN', 'PANELALPHA_ENGINE_CA', 'PANELALPHA_ENGINE_PUBLIC_URL'];

    /** The Engine keeps this prefix for what it hands the application. */
    public const RESERVED_PREFIX = 'PA_';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === []) {
            return;
        }
        // A JSON list decodes to keys 0, 1, …: naming "0" as the bad name would hide that the shape is wrong.
        if (! is_array($value) || array_is_list($value)) {
            $fail(self::NOT_A_MAP);

            return;
        }

        foreach ($value as $name => $entry) {
            $name = (string) $name;
            if (preg_match(self::PATTERN, $name) !== 1) {
                $fail(sprintf("'%s' is not a valid environment variable name. A name is a name of letters, digits and underscores, starting with a letter or an underscore.", mb_strimwidth($name, 0, 64, '…')));

                return;
            }
            // An empty value only removes a stored one, which the Engine allows for these names too.
            if (self::isReserved($name) && is_string($entry) && $entry !== '') {
                $fail(sprintf('%s is a name the Engine sets itself for the application, so a project cannot set it. Remove it or choose another name.', $name));

                return;
            }
        }
    }

    public static function isReserved(string $name): bool
    {
        return str_starts_with($name, self::RESERVED_PREFIX) || in_array($name, self::RESERVED, true);
    }
}
