<?php

namespace PanelAlpha\AiConsole\Support;

/** Typed reads of the `ai-console.*` config. */
final class Settings
{
    public static function int(string $key, int $default): int
    {
        return self::asInt(config('ai-console.'.$key, $default), $default);
    }

    public static function float(string $key, float $default): float
    {
        return self::asFloat(config('ai-console.'.$key, $default), $default);
    }

    public static function string(string $key, string $default): string
    {
        return self::asString(config('ai-console.'.$key, $default)) ?? $default;
    }

    public static function bool(string $key, bool $default): bool
    {
        return self::asBool(config('ai-console.'.$key, $default), $default);
    }

    /**
     * The non-empty strings of a list setting.
     *
     * @return list<string>
     */
    public static function strings(string $key): array
    {
        return self::asStrings(config('ai-console.'.$key, []));
    }

    /** A trimmed non-empty string, or null. */
    public static function asString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return list<string>
     */
    public static function asStrings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== ''));
    }

    private static function asInt(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    private static function asFloat(mixed $value, float $default): float
    {
        return is_numeric($value) ? (float) $value : $default;
    }

    private static function asBool(mixed $value, bool $default): bool
    {
        return is_bool($value) ? $value : (is_scalar($value) ? (bool) $value : $default);
    }
}
