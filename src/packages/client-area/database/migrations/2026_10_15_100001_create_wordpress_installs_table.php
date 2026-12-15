<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * State of the panel's "Install WordPress" job on a classic project (the
 * Engine has no install task for it). `params` keeps the install form,
 * encrypted (admin password), so a retry needs no new input.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wordpress_installs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->unique()->constrained('applications')->cascadeOnDelete();
            $table->string('status', 20);
            $table->text('params');
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wordpress_installs');
    }
};
