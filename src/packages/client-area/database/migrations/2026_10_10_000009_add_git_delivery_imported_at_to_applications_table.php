<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Newest Engine deploy-hook delivery `created_at` the panel has processed, so
 * deliveries whose `deploy_logs` rows were pruned are not imported again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('git_delivery_imported_at')->nullable()->after('git_webhook_id');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('git_delivery_imported_at');
        });
    }
};
