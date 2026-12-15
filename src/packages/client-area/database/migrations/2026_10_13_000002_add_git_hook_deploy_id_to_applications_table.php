<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Newest finished Engine deploy id the hook-deploy follower handled; null before
 * its first run, '' when that run found none. A new column because the retired
 * delivery import's `git_delivery_imported_*` state would replay old deploys.
 * Idempotent; dated before `apply_schema_rules_to_activity_logs_table`, which
 * must sort after every legacy migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('applications', 'git_hook_deploy_id')) {
            return;
        }

        Schema::table('applications', function (Blueprint $table): void {
            $table->string('git_hook_deploy_id', 32)->nullable()->after('git_delivery_imported_keys');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('applications', 'git_hook_deploy_id')) {
            return;
        }

        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('git_hook_deploy_id');
        });
    }
};
