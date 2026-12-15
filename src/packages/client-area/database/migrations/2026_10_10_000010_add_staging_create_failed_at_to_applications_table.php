<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps a staging whose creation failed: the Engine deletes the failed
 * destination and the sync would drop the row with the CA's retry/delete menu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('staging_create_failed_at')->nullable()->after('staging_of_id');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('staging_create_failed_at');
        });
    }
};
