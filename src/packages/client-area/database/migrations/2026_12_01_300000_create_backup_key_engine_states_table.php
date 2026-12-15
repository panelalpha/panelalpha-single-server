<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each Engine last answered about the panel's backup key
 * ({@see \PanelAlpha\ClientArea\Models\BackupKeyEngineState}): whether it takes
 * a key at all, the fingerprint of its current key and of the earlier ones it
 * reads with, whether it can still open them, and the last error of a sync.
 * Fingerprints only: a key is never written here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_key_engine_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('engine_id')->unique();
            $table->boolean('supported')->default(false);
            $table->string('fingerprint', 16)->nullable();
            $table->timestamp('set_at')->nullable();
            $table->json('earlier')->nullable();
            $table->boolean('unreadable')->default(false);
            $table->string('error_code')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_key_engine_states');
    }
};
