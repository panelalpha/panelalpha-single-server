<?php

namespace App\Support\Import1x;

use Generator;
use Illuminate\Support\Facades\File;
use PanelAlpha\ClientArea\Support\Payload;
use PharData;
use RuntimeException;

/**
 * What export-1x.sh wrote: manifest.json and tables/<table>.jsonl, one row
 * per line. JSON columns arrive decoded (MariaDB's JSON_OBJECT nests them).
 */
final class Export
{
    /**
     * @param  array<string, mixed>  $manifest
     */
    private function __construct(
        public readonly string $dir,
        private readonly array $manifest,
        private readonly ?string $unpacked = null,
    ) {}

    public static function open(string $path): self
    {
        $unpacked = is_dir($path) ? null : self::unpack($path);
        $dir = $unpacked ?? $path;
        $manifestFile = self::findManifest($dir);
        $manifest = Payload::object(json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR));
        if (($manifest['source'] ?? null) !== 'panelalpha-1.x' || ($manifest['format'] ?? null) !== 1) {
            if ($unpacked !== null) {
                File::deleteDirectory($unpacked);
            }
            throw new RuntimeException("{$manifestFile} is not an export of PanelAlpha 1.x (export-1x.sh, format 1)");
        }

        return new self(dirname($manifestFile), $manifest, $unpacked);
    }

    /**
     * Removes what open() unpacked: the export holds password hashes, tokens and the old APP_KEY.
     */
    public function close(): void
    {
        if ($this->unpacked !== null) {
            File::deleteDirectory($this->unpacked);
        }
    }

    public function appKey(): string
    {
        $key = Payload::string($this->manifest['app_key'] ?? '');
        if ($key === '') {
            throw new RuntimeException('the export carries no APP_KEY of the old panel');
        }

        return $key;
    }

    public function revision(): string
    {
        return Payload::string($this->manifest['revision'] ?? '');
    }

    public function exportedRows(string $table): int
    {
        return Payload::int(Payload::object($this->manifest['rows'] ?? null)[$table] ?? null) ?? 0;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return array_keys(Payload::object($this->manifest['rows'] ?? null));
    }

    public function has(string $table): bool
    {
        return is_file($this->file($table));
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(string $table): Generator
    {
        if (! $this->has($table)) {
            return;
        }
        $handle = fopen($this->file($table), 'rb');
        if ($handle === false) {
            throw new RuntimeException("cannot read {$this->file($table)}");
        }
        try {
            while (($line = fgets($handle)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                yield Payload::object(json_decode($line, true, 512, JSON_THROW_ON_ERROR));
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(string $table): array
    {
        return iterator_to_array($this->rows($table), false);
    }

    private function file(string $table): string
    {
        return "{$this->dir}/tables/{$table}.jsonl";
    }

    private static function unpack(string $archive): string
    {
        if (! is_file($archive)) {
            throw new RuntimeException("{$archive} is neither a directory nor a file");
        }
        $dir = storage_path('app/import-1x/'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($dir, 0700);
        (new PharData($archive))->extractTo($dir);

        return $dir;
    }

    private static function findManifest(string $dir): string
    {
        $nested = glob($dir.'/*/manifest.json');
        foreach ([$dir.'/manifest.json', ...($nested === false ? [] : $nested)] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        throw new RuntimeException("no manifest.json in {$dir}");
    }
}
