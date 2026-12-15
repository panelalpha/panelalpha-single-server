<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The values of an env file as the browser gets them: every non-empty value
 * reads as {@see MASK}, so a screen share or a screenshot of the editor shows
 * the names only. One value is read through the reveal endpoint, after a fresh
 * confirmation ({@see EnvFileConfirmation}).
 *
 * The editor still sends the whole file on save, with the masks of the values
 * nobody touched; {@see unmask()} puts the stored values back, so a save never
 * writes a mask over a real value.
 *
 * Lines are read as the Client Area's editor reads them (`env-vars.ts`): a
 * quoted value may span lines, and an inline comment after the value stays.
 */
final class EnvFileMask
{
    /** What a hidden value reads as: no real `.env` value looks like it. */
    public const string MASK = '••••••••';

    private const string VARIABLE = '/^(\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=)(.*)$/s';

    /**
     * The file with every non-empty value masked.
     */
    public static function mask(string $contents): string
    {
        $out = '';
        foreach (self::entries($contents) as $entry) {
            if ($entry['key'] === null || $entry['value'] === '') {
                $out .= $entry['text'].$entry['end'];

                continue;
            }
            $out .= $entry['prefix'].self::MASK.$entry['comment'].$entry['end'];
        }

        return $out;
    }

    /**
     * The submitted file with each masked value replaced by the stored one: a
     * line still reading `KEY=<mask>` keeps the `n`-th `KEY` of the stored file
     * as it is there. A masked key the stored file does not have cannot be
     * resolved and answers 422 instead of writing the mask.
     *
     * @throws ValidationException
     */
    public static function unmask(string $submitted, string $stored): string
    {
        if (! str_contains($submitted, self::MASK)) {
            return $submitted;
        }

        $storedByKey = [];
        foreach (self::entries($stored) as $entry) {
            if ($entry['key'] !== null) {
                $storedByKey[$entry['key']][] = $entry['text'];
            }
        }

        $out = '';
        $seen = [];
        foreach (self::entries($submitted) as $entry) {
            $key = $entry['key'];
            if ($key === null) {
                $out .= $entry['text'].$entry['end'];

                continue;
            }
            $occurrence = $seen[$key] = ($seen[$key] ?? -1) + 1;
            if ($entry['value'] !== self::MASK) {
                $out .= $entry['text'].$entry['end'];

                continue;
            }
            $candidates = $storedByKey[$key] ?? [];
            if ($candidates === []) {
                throw ValidationException::withMessages([
                    'contents' => [Payload::string(__('client-area::env_file.hidden_value_unknown', ['key' => $key]))],
                ]);
            }
            $original = $candidates[$occurrence] ?? $candidates[count($candidates) - 1];
            // A multi-line value keeps the submitted line ending between its lines.
            $out .= str_replace("\n", $entry['end'] === "\r\n" ? "\r\n" : "\n", $original).$entry['end'];
        }

        return $out;
    }

    /**
     * The value of the `occurrence`-th (0-based) `key` of the file, or null
     * when the file has no such variable.
     */
    public static function value(string $contents, string $key, int $occurrence = 0): ?string
    {
        $found = [];
        foreach (self::entries($contents) as $entry) {
            if ($entry['key'] === $key) {
                $found[] = $entry['value'];
            }
        }

        return $found === [] ? null : ($found[$occurrence] ?? $found[count($found) - 1]);
    }

    /**
     * The names a save adds, changes and removes, for the activity log; the
     * values themselves never go there. A key defined twice counts with its
     * last value, as an env reader takes it.
     *
     * @return array{added: list<string>, changed: list<string>, removed: list<string>}
     */
    public static function changes(string $before, string $after): array
    {
        $old = self::map($before);
        $new = self::map($after);
        $changes = ['added' => [], 'changed' => [], 'removed' => []];
        foreach ($new as $key => $value) {
            if (! array_key_exists($key, $old)) {
                $changes['added'][] = (string) $key;
            } elseif ($old[$key] !== $value) {
                $changes['changed'][] = (string) $key;
            }
        }
        foreach (array_keys($old) as $key) {
            if (! array_key_exists($key, $new)) {
                $changes['removed'][] = (string) $key;
            }
        }

        return $changes;
    }

    /**
     * @return array<string, string>
     */
    private static function map(string $contents): array
    {
        $map = [];
        foreach (self::entries($contents) as $entry) {
            if ($entry['key'] !== null) {
                $map[$entry['key']] = $entry['value'];
            }
        }

        return $map;
    }

    /**
     * The file as entries: a variable (one line, or the lines of a quoted
     * value that spans several) or any other line. `text` is the entry without
     * its last line ending (`end`); the lines of a multi-line value are joined
     * with `\n`.
     *
     * @return list<array{key: string|null, value: string, text: string, end: string, prefix: string, comment: string}>
     */
    private static function entries(string $contents): array
    {
        $lines = [];
        $ends = [];
        $offset = 0;
        while (preg_match('/\r?\n/', $contents, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $lines[] = substr($contents, $offset, $m[0][1] - $offset);
            $ends[] = $m[0][0];
            $offset = $m[0][1] + strlen($m[0][0]);
        }
        if ($offset < strlen($contents)) {
            $lines[] = substr($contents, $offset);
            $ends[] = '';
        }

        $entries = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            if (str_starts_with(ltrim($line), '#') || preg_match(self::VARIABLE, $line, $m) !== 1) {
                $entries[] = ['key' => null, 'value' => '', 'text' => $line, 'end' => $ends[$i], 'prefix' => '', 'comment' => ''];

                continue;
            }
            $raw = $m[3];
            $last = self::multilineEnd($lines, $i, $raw);
            if ($last !== $i) {
                $raw = implode("\n", array_merge([$raw], array_slice($lines, $i + 1, $last - $i)));
            }
            $entries[] = [
                'key' => $m[2],
                'value' => self::unquote($raw),
                'text' => implode("\n", array_slice($lines, $i, $last - $i + 1)),
                'end' => $ends[$last],
                'prefix' => $m[1],
                'comment' => self::inlineComment($raw),
            ];
            $i = $last;
        }

        return $entries;
    }

    /**
     * The index of the last line of a quoted value that opens on line `$start`
     * and closes on a later one; `$start` itself for any other value, and for
     * a quote that never closes.
     *
     * @param  list<string>  $lines
     */
    private static function multilineEnd(array $lines, int $start, string $raw): int
    {
        $quote = $raw[0] ?? '';
        if (($quote !== '"' && $quote !== "'") || self::closingQuote($raw, $quote) !== -1) {
            return $start;
        }
        $joined = $raw;
        $count = count($lines);
        for ($i = $start + 1; $i < $count; $i++) {
            $joined .= "\n".$lines[$i];
            if (self::closingQuote($joined, $quote) !== -1) {
                return $i;
            }
        }

        return $start;
    }

    private static function closingQuote(string $value, string $quote): int
    {
        $length = strlen($value);
        for ($i = 1; $i < $length; $i++) {
            if ($quote === '"' && $value[$i] === '\\') {
                $i++;

                continue;
            }
            if ($value[$i] === $quote) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * Quoted values lose their quotes (double quotes decode their escapes),
     * unquoted ones lose a trailing ` # comment`.
     */
    private static function unquote(string $raw): string
    {
        $quote = $raw[0] ?? '';
        if ($quote === '"' || $quote === "'") {
            $close = self::closingQuote($raw, $quote);
            if ($close > 0 && preg_match('/^\s*(?:#.*)?$/s', substr($raw, $close + 1)) === 1) {
                $inner = substr($raw, 1, $close - 1);
                if ($quote === "'") {
                    return $inner;
                }

                return (string) preg_replace_callback('/\\\\(.)/s', static fn (array $m): string => match ($m[1]) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '"' => '"',
                    '\\' => '\\',
                    default => $m[0],
                }, $inner);
            }
        }
        $hash = strpos($raw, ' #');

        return trim($hash === false ? $raw : substr($raw, 0, $hash));
    }

    /**
     * The whitespace and `# comment` after a value, kept on the masked line.
     */
    private static function inlineComment(string $raw): string
    {
        $quote = $raw[0] ?? '';
        if ($quote === '"' || $quote === "'") {
            $close = self::closingQuote($raw, $quote);
            if ($close === -1) {
                return '';
            }
            $rest = substr($raw, $close + 1);

            return preg_match('/^\s*#/', $rest) === 1 ? $rest : '';
        }
        $hash = strpos($raw, ' #');
        if ($hash === false) {
            return '';
        }
        $before = substr($raw, 0, $hash);

        return substr($before, strlen(rtrim($before))).substr($raw, $hash);
    }
}
