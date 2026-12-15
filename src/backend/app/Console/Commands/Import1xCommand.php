<?php

namespace App\Console\Commands;

use App\Support\Import1x\Export;
use App\Support\Import1x\Importer;
use Illuminate\Console\Command;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * Loads a PanelAlpha 1.9.x panel's data, as `scripts/import-1x/export-1x.sh`
 * wrote it, into this panel: users, admins, plans, services, projects and the
 * rest the two panels share. See scripts/import-1x/README.md.
 */
class Import1xCommand extends Command
{
    protected $signature = 'panel:import-1x
        {export : the export directory or the .tar.gz export-1x.sh wrote}
        {--engine=* : <old server id>=<engine id> to name the Engine an old PanelAlpha server is now; default: matched by address}
        {--force : import into a panel that already has users, admins or services, replacing them}
        {--dry-run : read the export and report what would be imported, change nothing}';

    protected $description = 'Import the data of a PanelAlpha 1.9.x panel';

    public function handle(Importer $importer): int
    {
        $export = null;
        try {
            $export = Export::open(Payload::string($this->argument('export')));
            $report = $importer->run(
                $export,
                self::engineMap(Payload::strings($this->option('engine'))),
                (bool) $this->option('force'),
                (bool) $this->option('dry-run'),
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            if ($this->output->isVerbose()) {
                $this->line($e->getFile().':'.$e->getLine()."\n".$e->getTraceAsString());
            }

            return self::FAILURE;
        } finally {
            $export?->close();
        }

        $this->table(['Table', 'Exported', 'Imported', 'Note'], $report->tableRows());
        foreach ($report->notCarried() as $line) {
            $this->warn($line);
        }
        $this->info($report->summary());
        if (! $report->dryRun) {
            $this->line('The full report: '.storage_path('app/import-1x-report.json'));
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $pairs
     * @return array<int, int|null>
     */
    private static function engineMap(array $pairs): array
    {
        $map = [];
        foreach ($pairs as $pair) {
            if (preg_match('/^(\d+)=(\d+|new)$/', $pair, $m) !== 1) {
                throw new \InvalidArgumentException("--engine expects <old server id>=<engine id>|new, got '{$pair}'");
            }
            $map[(int) $m[1]] = $m[2] === 'new' ? null : (int) $m[2];
        }

        return $map;
    }
}
