<?php

namespace App\Console\Commands;

use App\Support\Import1x\Export;
use App\Support\Import1x\Importer;
use App\Support\Import1x\Report;
use App\Support\Import1x\WpCloudStagings;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Command;
use RuntimeException;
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
        {export? : the export directory or the .tar.gz export-1x.sh wrote}
        {--engine=* : <old server id>=<engine id> to name the Engine an old PanelAlpha server is now; default: matched by address}
        {--force : import into a panel that already has users, admins or services, replacing them}
        {--dry-run : read the export and report what would be imported, change nothing}
        {--wp-cloud-stagings : on a panel imported already, only link each WP Cloud staging site to its live project; without an export, as the report of that import lists them}';

    protected $description = 'Import the data of a PanelAlpha 1.9.x panel';

    public function handle(Importer $importer): int
    {
        $export = null;
        try {
            $export = $this->argument('export') === null ? null : Export::open(Payload::string($this->argument('export')));
            if ($this->option('wp-cloud-stagings')) {
                return $this->linkWpCloudStagings($export);
            }
            if ($export === null) {
                throw new RuntimeException('Name the export to import: the directory or the .tar.gz export-1x.sh wrote.');
            }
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

        return $this->printReport($report);
    }

    /**
     * A panel imported before the import carried WP Cloud stagings: each one
     * is linked to its live project, nothing else changes. A new export of the
     * old panel names them; without one, the report that import saved does.
     */
    private function linkWpCloudStagings(?Export $export): int
    {
        if (! WpCloudStagings::served()) {
            $this->error('Only a Multi Server Business panel keeps WP Cloud stagings.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        DB::beginTransaction();
        try {
            $linked = ($export !== null ? WpCloudStagings::of($export) : WpCloudStagings::ofReport(self::savedNotCarried()))->linkImported();
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        foreach ($linked as $line) {
            $this->line($line);
        }
        $this->info(sprintf('%d WP Cloud staging sites %s.', count($linked), $dryRun ? 'would be linked (dry run)' : 'linked'));

        return self::SUCCESS;
    }

    /**
     * What the last import of this panel did not carry, from its saved report.
     *
     * @return list<string>
     */
    private static function savedNotCarried(): array
    {
        $file = storage_path(Report::FILE);
        if (! is_file($file)) {
            throw new RuntimeException("No export named and no saved import report at {$file}: export the old panel again and name the export.");
        }
        $report = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        return is_array($report) ? Payload::strings($report['not_carried'] ?? []) : [];
    }

    private function printReport(Report $report): int
    {
        $this->table(['Table', 'Exported', 'Imported', 'Note'], $report->tableRows());
        foreach ($report->notCarried() as $line) {
            $this->warn($line);
        }
        $this->info($report->summary());
        if (! $report->dryRun) {
            $this->line('The full report: '.storage_path(Report::FILE));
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
