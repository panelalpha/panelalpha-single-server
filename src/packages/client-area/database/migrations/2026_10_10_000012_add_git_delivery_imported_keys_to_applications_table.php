<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery keys already notified without a deploy row: the watermark compares
 * with `<`, so a same-second failure without `deploy_id` would repeat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->json('git_delivery_imported_keys')->nullable()->after('git_delivery_imported_at');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('git_delivery_imported_keys');
        });
    }
};
