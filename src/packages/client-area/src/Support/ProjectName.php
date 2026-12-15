<?php

namespace PanelAlpha\ClientArea\Support;

use Illuminate\Support\Str;

/**
 * Engine project-name rules (`core/app/Rules/ProjectName.php`): a username is
 * 3-15 characters, lowercase letters and digits, starting with a letter. The
 * panel builds a suggestion from a user-supplied label (e.g. an uploaded
 * archive's file name) before sending it as the Engine `name`.
 */
final class ProjectName
{
    public const PATTERN = '^[a-z][a-z0-9]{2,14}$';

    /** The Engine's suffix of a generated name: four digits (HostingUsername::SUFFIX_LENGTH). */
    private const SUFFIX_LENGTH = 4;

    private const MAX_LENGTH = 15;

    /**
     * The nearest valid project name, or null when too little of the value
     * survives. The Engine's `ProjectName::suggest()` algorithm, after
     * accented letters are spelled in ASCII: dropping them as bytes left
     * `üñí-ç.zip` as `zip`, a name with nothing of the file's own.
     */
    public static function suggest(string $value): ?string
    {
        $name = (string) preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($value)));
        $name = substr(ltrim($name, '0123456789'), 0, 15);

        return strlen($name) >= 3 ? $name : null;
    }

    /**
     * A valid name's stem with a numeric suffix, cut so the whole stays within
     * the 15 characters (the Engine's `HostingUsername::stemForSuffix()`).
     */
    public static function withSuffix(string $name, int $suffix): string
    {
        return substr($name, 0, self::MAX_LENGTH - self::SUFFIX_LENGTH).$suffix;
    }
}
