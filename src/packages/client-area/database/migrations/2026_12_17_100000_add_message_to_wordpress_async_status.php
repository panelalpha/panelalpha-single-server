<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a plugin/theme install or update failed, the text its notification
 * gave: the list a caller polls shows it on the failed row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wordpress_async_status', function (Blueprint $table): void {
            $table->text('message')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('wordpress_async_status', function (Blueprint $table): void {
            $table->dropColumn('message');
        });
    }
};
