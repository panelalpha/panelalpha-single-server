<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps a deleted project's activity rows with `application_id = null`; the
 * delete request's own row carries an Application snapshot in its payload.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->dropForeign(['application_id']);
            $table->foreign('application_id')->references('id')->on('applications')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->dropForeign(['application_id']);
            $table->foreign('application_id')->references('id')->on('applications')->cascadeOnDelete();
        });
    }
};
