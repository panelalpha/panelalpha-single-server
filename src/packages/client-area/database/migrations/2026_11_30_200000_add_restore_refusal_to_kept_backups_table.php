<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Engine's refusal code and version for a kept backup it would not restore
 * ({@see \PanelAlpha\ClientArea\Projects\KeptBackups::refuseRestore()}). The
 * record stays but is not offered: for good after a changed APP_KEY or without
 * account configuration, otherwise while that Engine version runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kept_backups', function (Blueprint $table): void {
            $table->string('restore_refused_code')->nullable()->after('expires_at');
            $table->string('restore_refused_engine_version')->nullable()->after('restore_refused_code');
        });
    }

    public function down(): void
    {
        Schema::table('kept_backups', function (Blueprint $table): void {
            $table->dropColumn(['restore_refused_code', 'restore_refused_engine_version']);
        });
    }
};
