<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the unused `applications.engine_usage` usage cache: storage comes from
 * the mirrored `disk` block and bandwidth is read live. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('applications', 'engine_usage')) {
            Schema::table('applications', function (Blueprint $table): void {
                $table->dropColumn('engine_usage');
            });
        }
    }

    /**
     * Puts the column back (empty) so rolling back past it leaves the schema the
     * pushed add migration expects to drop.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('applications', 'engine_usage')) {
            Schema::table('applications', function (Blueprint $table): void {
                $table->json('engine_usage')->nullable()->after('engine_payload');
            });
        }
    }
};
