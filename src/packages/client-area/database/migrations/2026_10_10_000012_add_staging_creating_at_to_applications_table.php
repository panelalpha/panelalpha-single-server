<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps a staging row while its copy runs: the Engine deletes a failed
 * destination, and a sync before the watcher's poll would drop the row and
 * its `create_staging_failed` outcome.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('staging_creating_at')->nullable()->after('staging_create_failed_at');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('staging_creating_at');
        });
    }
};
