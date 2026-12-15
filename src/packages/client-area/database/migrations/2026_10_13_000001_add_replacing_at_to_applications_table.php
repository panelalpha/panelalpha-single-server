<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suspends the sync's delete of a row whose classic project
 * `ReplaceClassicOnboardingProjectJob` is recreating as a container project,
 * so the CA keeps its id. A marker older than the job's window is ignored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('replacing_at')->nullable()->after('onboarding_at');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('replacing_at');
        });
    }
};
