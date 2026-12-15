<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The log records admins too: an admin's call has an `admin_id` and no
 * `user_id`, so `user_id` becomes nullable (its FK stays). The table is created
 * by client-area's `2026_11_24_200000_create_api_activity_logs_table.php`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_activity_logs', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            // No FK: the admins table is the paid editions' only.
            $table->unsignedBigInteger('admin_id')->nullable()->after('user_id');

            // Also the index of every `admin_id` lookup.
            $table->index(['admin_id', 'created_at']);
        });
    }

    public function down(): void
    {
        // An admin's row has no user, which the old column cannot hold.
        DB::table('api_activity_logs')->whereNull('user_id')->delete();

        Schema::table('api_activity_logs', function (Blueprint $table): void {
            $table->dropIndex(['admin_id', 'created_at']);
            $table->dropColumn('admin_id');
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};
