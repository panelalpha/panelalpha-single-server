<?php

use App\Support\Import1x\WpCloudStagings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * A Multi panel imported from 1.x before the import carried WP Cloud stagings
 * lists each staging site as a project of its own. The report that import saved
 * names each one with its live project, so the update links them as
 * `panel:import-1x --wp-cloud-stagings` does. A failure is logged with that
 * command and never stops the panel's start.
 */
return new class extends Migration
{
    private const string COMMAND = 'php artisan panel:import-1x --wp-cloud-stagings';

    public function up(): void
    {
        if (! WpCloudStagings::served()) {
            return;
        }
        try {
            $linked = DB::transaction(static fn (): array => WpCloudStagings::ofSavedReport()?->linkImported() ?? []);
        } catch (Throwable $e) {
            Log::warning('The WP Cloud stagings of the 1.x import were not linked to their live projects; run '.self::COMMAND.'.', ['message' => $e->getMessage()]);

            return;
        }
        foreach ($linked as $line) {
            Log::info('WP Cloud staging of the 1.x import linked: '.$line);
        }
    }

    public function down(): void
    {
        // Nothing to undo: a linked staging is what the import makes now.
    }
};
