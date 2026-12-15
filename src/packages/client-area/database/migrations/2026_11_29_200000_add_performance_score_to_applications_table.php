<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lighthouse performance scores (desktop, mobile, 0..1) the Engine measures
 * with the screenshot after a deploy; it keeps no report. Null until measured.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->json('performance_score')->nullable()->after('screenshot_time');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('performance_score');
        });
    }
};
