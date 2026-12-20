<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps who made an admin's call with the entry, as the activity log does: the
 * admins table is the paid editions' only, and a deleted admin's row is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_activity_logs', function (Blueprint $table): void {
            $table->string('actor_name')->nullable()->after('admin_id');
            $table->string('actor_email')->nullable()->after('actor_name');
        });
    }

    public function down(): void
    {
        Schema::table('api_activity_logs', function (Blueprint $table): void {
            $table->dropColumn(['actor_name', 'actor_email']);
        });
    }
};
