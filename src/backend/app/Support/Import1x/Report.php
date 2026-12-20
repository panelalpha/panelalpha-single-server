<?php

namespace App\Support\Import1x;

/**
 * What an import did, table by table, and what it could not carry.
 */
final class Report
{
    /** Where an import keeps its report, under the panel's storage. */
    public const string FILE = 'app/import-1x-report.json';

    /** @var array<string, array{exported: int, imported: int, note: string}> */
    private array $tables = [];

    /** @var list<string> */
    private array $notCarried = [];

    public function __construct(public readonly bool $dryRun) {}

    public function record(string $table, int $exported, int $imported, string $note = ''): void
    {
        $this->tables[$table] = ['exported' => $exported, 'imported' => $imported, 'note' => $note];
    }

    /**
     * @return list<string>
     */
    public function notCarried(?string $line = null): array
    {
        if ($line !== null) {
            $this->notCarried[] = $line;
        }

        return $this->notCarried;
    }

    /**
     * @return list<array{0: string, 1: int, 2: int, 3: string}>
     */
    public function tableRows(): array
    {
        ksort($this->tables);
        $rows = [];
        foreach ($this->tables as $name => $t) {
            $rows[] = [$name, $t['exported'], $t['imported'], $t['note']];
        }

        return $rows;
    }

    /**
     * @return array<string, array{exported: int, imported: int, note: string}>
     */
    public function tables(): array
    {
        return $this->tables;
    }

    public function summary(): string
    {
        $imported = array_sum(array_column($this->tables, 'imported'));
        $prefix = $this->dryRun ? 'Dry run: would import' : 'Imported';

        return sprintf('%s %d rows into %d tables; %d items not carried over.', $prefix, $imported, count($this->tables), count($this->notCarried));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['dry_run' => $this->dryRun, 'tables' => $this->tables, 'not_carried' => $this->notCarried];
    }
}
