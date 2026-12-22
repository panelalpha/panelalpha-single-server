<?php

namespace PanelAlpha\ClientArea\Hosting;

/**
 * One page of a log file read from its end (the paged log view of
 * client-area-next): page 1 is the newest WINDOW bytes, page 2 the WINDOW
 * bytes before them, and so on.
 *
 * - The effective size is the snapshot (the size page 1 reported) when
 *   `0 < snapshot <= fileSize`, otherwise the file's size, so the page numbers
 *   stay put while the file grows.
 * - `pages = max(1, ceil(size / WINDOW))`; page k covers `[start, end)` with
 *   `end = size - (k - 1) * WINDOW` and `start = max(0, end - WINDOW)`.
 * - The read is `readFirst..readLast` (inclusive, a `Range: bytes=` value):
 *   one byte before `start` (to tell whether `start` begins a line) and up to
 *   TAIL_EXTRA bytes after `end` (to complete the last line), never past the
 *   file's real end.
 * - A page holds the lines whose first byte lies in `[start, end)`, in file
 *   order and without their `\n`; a line that began before `start` belongs to
 *   the next page. The last line is completed up to its `\n` within TAIL_EXTRA
 *   bytes; a longer one is cut there and goes on at the top of the page before
 *   it, with CUT at both ends of the cut.
 *
 * Pure: no Laravel, no I/O.
 */
final class LogWindow
{
    /** Bytes of the file one page covers. */
    public const int WINDOW = 16384;

    /** Bytes read past a page's end to complete its last line. */
    public const int TAIL_EXTRA = 8192;

    /** Marks where a line too long for one page was cut. */
    public const string CUT = '…';

    private function __construct(
        public readonly int $size,
        public readonly int $pages,
        public readonly int $start,
        public readonly int $end,
        public readonly int $readFirst,
        public readonly int $readLast,
    ) {}

    /**
     * @throws \OutOfRangeException when the page is below 1 or past the last page
     */
    public static function for(int $fileSize, ?int $snapshot, int $page): self
    {
        $fileSize = max(0, $fileSize);
        $size = $snapshot !== null && $snapshot > 0 && $snapshot <= $fileSize ? $snapshot : $fileSize;
        $pages = max(1, intdiv($size + self::WINDOW - 1, self::WINDOW));

        if ($page < 1 || $page > $pages) {
            throw new \OutOfRangeException("Page {$page} is outside 1..{$pages}.");
        }

        $end = $size - ($page - 1) * self::WINDOW;
        $start = max(0, $end - self::WINDOW);

        return new self(
            $size,
            $pages,
            $start,
            $end,
            max($start - 1, 0),
            min($end - 1 + self::TAIL_EXTRA, $fileSize - 1),
        );
    }

    /** Whether the page has bytes to read (an empty file has none). */
    public function hasBytes(): bool
    {
        return $this->end > $this->start && $this->readLast >= $this->readFirst;
    }

    /**
     * The page's lines from the bytes read at `readFirst..readLast`.
     *
     * @return list<string>
     */
    public function lines(string $bytes): array
    {
        if (! $this->hasBytes()) {
            return [];
        }

        $continuesAt = $this->continuationStart($bytes);
        $position = $continuesAt ?? $this->firstLineStart($bytes);
        $length = strlen($bytes);
        $to = $this->end - $this->readFirst;

        $lines = [];
        while ($position < $to && $position < $length) {
            $newline = strpos($bytes, "\n", $position);
            $lines[] = $newline === false
                ? $this->unfinishedLine($bytes, $position)
                : substr($bytes, $position, $newline - $position);
            $position = $newline === false ? $length : $newline + 1;
        }

        if ($continuesAt !== null && $lines !== []) {
            $lines[0] = self::CUT.$lines[0];
        }

        return $lines;
    }

    /**
     * Offset in $bytes of the first line that begins inside the window, whose
     * first byte is preceded by the one read to tell whether a line ends there.
     */
    private function firstLineStart(string $bytes): int
    {
        if ($this->start === 0) {
            return 0;
        }

        $newline = strpos($bytes, "\n");

        return $newline === false ? strlen($bytes) : $newline + 1;
    }

    /**
     * Offset in $bytes where the older page cut the line that runs into this
     * one; null when that page holds the line whole.
     */
    private function continuationStart(string $bytes): ?int
    {
        if ($this->start === 0) {
            return null;
        }

        $cut = $this->cutOffset($this->start);
        if ($cut >= strlen($bytes) || str_contains(substr($bytes, 0, $cut + 1), "\n")) {
            return null;
        }

        return self::characterStart($bytes, $cut);
    }

    /** The last line read, which has no `\n`: whole at the file's end, else cut. */
    private function unfinishedLine(string $bytes, int $position): string
    {
        $cut = $this->cutOffset($this->end);

        return $cut >= strlen($bytes)
            ? substr($bytes, $position)
            : substr($bytes, $position, self::characterStart($bytes, $cut) - $position).self::CUT;
    }

    /**
     * Offset in the bytes read of the cut in a line that runs over the window
     * edge $edge: the last byte the older page reads, which tells it whether
     * the line goes on.
     */
    private function cutOffset(int $edge): int
    {
        return $edge + self::TAIL_EXTRA - 1 - $this->readFirst;
    }

    /**
     * $offset, or the start of the UTF-8 character it would split. Only the
     * bytes before $offset are read, so both pages find the same place.
     */
    private static function characterStart(string $bytes, int $offset): int
    {
        for ($back = 1; $back <= 3 && $back <= $offset; $back++) {
            $byte = ord($bytes[$offset - $back]);
            if ($byte < 0x80) {
                return $offset;
            }
            if ($byte >= 0xC0) {
                $width = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : 2);

                return $width > $back ? $offset - $back : $offset;
            }
        }

        return $offset;
    }
}
