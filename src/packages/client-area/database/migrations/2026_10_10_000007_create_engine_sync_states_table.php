<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-Engine "a successful sync happened" marker, so `/home` can tell "never
 * synced" from "synced, no projects" (an Engine without projects has no rows).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engine_sync_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('engine_id')->unique();
            $table->timestamp('synced_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engine_sync_states');
    }
};
