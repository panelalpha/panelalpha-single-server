<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks the classic project the plain domain step created: the Engine refuses
 * to attach a git source to a classic project, so `POST /projects/deploy`
 * replaces it with a container project. Cleared once deployed or replaced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('onboarding_at')->nullable()->after('onboarding_files_at');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('onboarding_at');
        });
    }
};
