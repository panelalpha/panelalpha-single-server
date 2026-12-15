<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What turning Debug Mode on changed in a project's wp-config besides
 * WP_DEBUG: each constant the panel set, with the value it had before (null:
 * the panel added it). Turning Debug Mode off puts them back
 * ({@see \PanelAlpha\ClientArea\Projects\WordPressService::setDebugMode()}).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->json('debug_mode_restore')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('debug_mode_restore');
        });
    }
};
