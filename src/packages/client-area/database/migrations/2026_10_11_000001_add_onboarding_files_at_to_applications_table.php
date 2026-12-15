<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files-onboarding marker, set by the files domain step once the Engine create
 * task finished and cleared by the first accepted deploy. The onboarding
 * upload/deploy require it, so they never touch a live site's installation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('onboarding_files_at')->nullable()->after('staging_create_failed_at');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('onboarding_files_at');
        });
    }
};
