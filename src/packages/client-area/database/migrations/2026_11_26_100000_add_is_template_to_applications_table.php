<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A project template (Admin Area > Projects > Templates) is a frozen copy of a
 * project kept on the Engine. Its row is marked so every read that hides the
 * panel's own project hides it too (`Application::scopeExcludingSelf`): no
 * user, service, list, count or single-server adoption sees it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->boolean('is_template')->default(false)->after('staging_of_id');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('is_template');
        });
    }
};
