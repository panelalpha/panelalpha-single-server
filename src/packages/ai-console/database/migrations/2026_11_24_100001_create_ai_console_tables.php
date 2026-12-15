<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI Console's own state next to laravel/ai's conversation store.
 *
 * `ai_console_conversations` – one row per console conversation: its owner,
 * whether a turn runs, and the compaction state (the summary of the turns
 * before `compacted_through`, the context size the provider last reported,
 * the count of compactions and `compaction_history`: the newest compactions,
 * each with its trigger, boundary and summary, for the timeline).
 *
 * `ai_console_tokens` – the Connect AI token the console minted for a user
 * (`McpTokenService::mint`). Unlike a Connect AI token the console must call
 * the Engine with it, so the secret is kept, encrypted with the app key.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::create('ai_console_conversations', function (Blueprint $table) use ($usersTable): void {
            $table->string('id', 36)->primary();
            $table->foreignId('user_id')->constrained($usersTable)->cascadeOnDelete();
            $table->string('status', 25)->default('idle');
            $table->string('invocation_id', 36)->nullable();
            $table->timestamp('running_since')->nullable();
            $table->text('last_error')->nullable();
            $table->longText('summary')->nullable();
            $table->string('compacted_through', 36)->nullable();
            $table->unsignedInteger('context_tokens')->default(0);
            $table->unsignedInteger('compactions')->default(0);
            $table->json('compaction_history')->nullable();
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
        });

        Schema::create('ai_console_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained($usersTable)->cascadeOnDelete();
            $table->unsignedBigInteger('engine_id');
            $table->unsignedBigInteger('engine_token_id');
            $table->text('token');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_console_tokens');
        Schema::dropIfExists('ai_console_conversations');
    }
};
