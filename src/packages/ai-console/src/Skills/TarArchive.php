<?php

namespace PanelAlpha\AiConsole\Skills;

/**
 * Reads the entries of an uncompressed tar archive held in memory (ustar,
 * with the pax `x`/`g` and GNU `L` long-name headers GitHub's archives use).
 * Nothing is written to disk: the caller decides which entry it takes and
 * where it goes.
 *
 * Each entry is its path (as stored, without a leading `./`), its type
 * (`file`, `dir`, `link`, `symlink` or `other`), its size and its bytes
 * (only for a file).
 */
final class TarArchive
{
    private const int BLOCK = 512;

    /**
     * @return iterable<int, array{path: string, type: string, size: int, data: string}>
     *
     * @throws SkillsSyncException when the archive is cut short or a header is broken
     */
    public static function entries(string $tar): iterable
    {
        $offset = 0;
        $length = strlen($tar);
        $longName = null;
        $paxPath = null;

        while ($offset + self::BLOCK <= $length) {
            $header = substr($tar, $offset, self::BLOCK);
            $offset += self::BLOCK;

            // Two zero blocks end the archive; one is enough to stop.
            if (trim($header, "\0") === '') {
                return;
            }
            if (! self::checksumMatches($header)) {
                throw new SkillsSyncException('The skills archive is damaged (a header checksum does not match).');
            }

            $size = self::octal(substr($header, 124, 12));
            if ($size === null || $offset + $size > $length) {
                throw new SkillsSyncException('The skills archive is damaged (an entry runs past its end).');
            }
            $flag = $header[156];
            $data = substr($tar, $offset, $size);
            $offset += intdiv($size + self::BLOCK - 1, self::BLOCK) * self::BLOCK;

            // Headers that describe the next entry.
            if ($flag === 'L') {
                $longName = rtrim($data, "\0");

                continue;
            }
            if ($flag === 'x') {
                $paxPath = self::paxPath($data) ?? $paxPath;

                continue;
            }
            if ($flag === 'g' || $flag === 'K') {
                continue;
            }

            $name = self::field($header, 0, 100);
            $prefix = substr($header, 257, 5) === 'ustar' ? self::field($header, 345, 155) : '';
            $path = $paxPath ?? $longName ?? ($prefix !== '' ? $prefix.'/'.$name : $name);
            $longName = $paxPath = null;

            if (str_starts_with($path, './')) {
                $path = substr($path, 2);
            }

            $type = match ($flag) {
                '0', "\0", '7' => 'file',
                '5' => 'dir',
                '1' => 'link',
                '2' => 'symlink',
                default => 'other',
            };

            yield ['path' => $path, 'type' => $type, 'size' => $size, 'data' => $type === 'file' ? $data : ''];
        }
    }

    /** A NUL-terminated header field. */
    private static function field(string $header, int $start, int $length): string
    {
        $value = substr($header, $start, $length);
        $end = strpos($value, "\0");

        return $end === false ? $value : substr($value, 0, $end);
    }

    /** An octal number field; null for a base-256 or garbled one. */
    private static function octal(string $field): ?int
    {
        $digits = trim($field, " \0");
        if ($digits === '') {
            return 0;
        }

        return preg_match('/\A[0-7]{1,11}\z/', $digits) === 1 ? (int) octdec($digits) : null;
    }

    /** The header's checksum: the sum of its bytes with the checksum field read as spaces. */
    private static function checksumMatches(string $header): bool
    {
        $stored = self::octal(substr($header, 148, 8));
        if ($stored === null) {
            return false;
        }
        $sum = 0;
        $blank = substr_replace($header, str_repeat(' ', 8), 148, 8);
        for ($i = 0; $i < self::BLOCK; $i++) {
            $sum += ord($blank[$i]);
        }

        return $sum === $stored;
    }

    /** The `path` record of a pax extended header (`<length> path=<value>\n`). */
    private static function paxPath(string $data): ?string
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $space = strpos($data, ' ', $offset);
            if ($space === false) {
                return null;
            }
            $size = (int) substr($data, $offset, $space - $offset);
            if ($size <= 0) {
                return null;
            }
            $record = substr($data, $space + 1, $size - ($space - $offset) - 2);
            if (str_starts_with($record, 'path=')) {
                return substr($record, 5);
            }
            $offset += $size;
        }

        return null;
    }
}
