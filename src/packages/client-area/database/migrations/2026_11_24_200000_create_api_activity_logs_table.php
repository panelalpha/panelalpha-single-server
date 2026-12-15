<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The panel's own log of what API tokens did: MCP tool calls through
 * `<panel>/mcp` and REST calls through `<panel>/api/engine`, each with the
 * server it went to. Kept 30 days.
 *
 * Never stored: headers, the bearer, request or response bodies, query
 * strings, or tool arguments other than the project name.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::create('api_activity_logs', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->string('kind', 8);
            $table->string('token_type', 16);
            // No FK: the row outlives its token.
            $table->unsignedBigInteger('token_id')->nullable();
            $table->string('token_name');
            $table->foreignId('user_id')->constrained($usersTable)->cascadeOnDelete();
            // No FK: the `engines` table exists only in Multi.
            $table->unsignedBigInteger('engine_id');
            $table->string('project')->nullable();
            $table->string('action')->nullable();
            $table->string('method', 10)->nullable();
            $table->string('path', 2048)->nullable();
            $table->string('status', 16);
            $table->string('error_message', 512)->nullable();
            $table->unsignedInteger('duration_ms');
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['kind', 'user_id', 'token_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_activity_logs');
    }
};
