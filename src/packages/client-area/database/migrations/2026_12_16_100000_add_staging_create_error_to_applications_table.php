<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why the last staging copy of a staging project failed, as the watcher
 * learned it (the Engine's error, or the watcher's own reason). The Engine
 * drops a failed destination, so the panel keeps the reason the project
 * shows beside its `failed` status.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->text('staging_create_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('staging_create_error');
        });
    }
};
