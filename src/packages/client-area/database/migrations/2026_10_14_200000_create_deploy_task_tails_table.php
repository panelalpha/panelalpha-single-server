<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The log tail of a watched deploy task that ended without a deploy log of its
 * own (failed or cancelled early, or its log deleted by a rollback), one row
 * per Engine task; the Engine's deploy history cannot list it. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deploy_task_tails')) {
            return;
        }

        Schema::create('deploy_task_tails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('applications')->cascadeOnDelete();
            $table->unsignedBigInteger('engine_task_id');
            $table->string('engine_deploy_id')->nullable();
            $table->string('source_type');
            $table->string('status');
            $table->longText('lines')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['application_id', 'engine_task_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deploy_task_tails');
    }
};
