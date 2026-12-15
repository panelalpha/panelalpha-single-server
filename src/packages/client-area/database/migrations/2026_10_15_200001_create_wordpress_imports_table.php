<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which Engine WordPress migration belongs to which project, and its last
 * status. `source` holds the start request (wp-admin password or plugin
 * token), encrypted, until the Engine accepted it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wordpress_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->unique()->constrained('applications')->cascadeOnDelete();
            $table->unsignedBigInteger('engine_migration_id')->nullable();
            $table->string('method', 20);
            $table->string('source_url', 2048);
            $table->string('status', 20);
            $table->text('source')->nullable();
            $table->json('engine_status')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wordpress_imports');
    }
};
