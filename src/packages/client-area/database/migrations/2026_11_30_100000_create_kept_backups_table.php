<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backups an Engine kept when the panel deleted their project with
 * `keep_backups` ({@see \PanelAlpha\ClientArea\Models\KeptBackup}): the Engine
 * knows nothing of the panel's users, so the panel records the owner
 * (`user_id`, null in Community) and the service.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kept_backups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('engine_id');
            $table->unsignedBigInteger('engine_backup_id');
            $table->string('project_username');
            $table->string('domain')->nullable();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('service_id')->nullable();
            $table->string('project_kind')->nullable();
            $table->string('kind')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->timestamp('backup_created_at')->nullable();
            $table->timestamp('project_deleted_at');
            $table->timestamp('expires_at')->nullable();
            $table->json('engine_data')->nullable();
            $table->timestamps();

            $table->unique(['engine_id', 'engine_backup_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kept_backups');
    }
};
