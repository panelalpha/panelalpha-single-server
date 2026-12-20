<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the customer ignored the Git page's drift banner. The Engine says only
 * that the checkout has local changes, not which, so the banner stays hidden
 * until the checkout is seen clean again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('git_drift_ignored_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('git_drift_ignored_at');
        });
    }
};
