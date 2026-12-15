<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A project's disk-limit episode ({@see \PanelAlpha\ClientArea\DiskLimits\DiskLimitEnforcer}):
 * since when it is over its plan's disk limit, when its users were told, and
 * when the panel suspended it for that (`disk_limit`, the only suspension the
 * panel lifts on its own).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('disk_over_since')->nullable();
            $table->timestamp('disk_warned_at')->nullable();
            $table->timestamp('disk_suspended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn(['disk_over_since', 'disk_warned_at', 'disk_suspended_at']);
        });
    }
};
