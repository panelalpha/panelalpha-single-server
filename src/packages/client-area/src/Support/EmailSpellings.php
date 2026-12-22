<?php

namespace PanelAlpha\ClientArea\Support;

use Normalizer;

/**
 * One e-mail address in the spellings a row may store it in. Unicode writes an
 * accented letter as one character or as a letter with a combining mark; the
 * two look the same, but the database compares them byte by byte.
 */
final class EmailSpellings
{
    /** The spelling the panel stores and compares: trimmed, lower-cased and composed (NFC). */
    public static function stored(string $email): string
    {
        return self::normalized(mb_strtolower(trim($email)), Normalizer::FORM_C);
    }

    /**
     * What `LOWER(email)` of a row with this address can be. SQLite's `LOWER()`
     * folds ASCII only, so a row stored before with an upper-case letter beyond
     * ASCII is found by the ASCII-folded input.
     *
     * @return list<string>
     */
    public static function lowered(string $email): array
    {
        $stored = self::stored($email);

        return array_values(array_unique([
            $stored,
            self::normalized($stored, Normalizer::FORM_D),
            mb_strtolower(trim($email)),
            strtolower(trim($email)),
        ]));
    }

    private static function normalized(string $text, int $form): string
    {
        $normalized = Normalizer::normalize($text, $form);

        return is_string($normalized) ? $normalized : $text;
    }
}
