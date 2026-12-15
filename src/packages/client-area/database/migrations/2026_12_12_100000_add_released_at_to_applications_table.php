<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the panel unassigned a project from its service (a purged client, a
 * terminated service, the admin's unassign); null for a project nobody owned
 * yet and for one that has a service. A paid edition's Single Server sync
 * adopts only the projects never released onto the default service.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('released_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('released_at');
        });
    }
};
