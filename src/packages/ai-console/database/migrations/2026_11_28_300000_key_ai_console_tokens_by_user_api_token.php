<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * `ai_console_tokens` keeps the console's Connect AI MCP key
 * (`user_api_tokens`) instead of an Engine MCP token: the console calls the
 * panel's own MCP server. The Engine tokens it kept are of no further use and
 * are dropped; the next turn mints a key.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::dropIfExists('ai_console_tokens');
        Schema::create('ai_console_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained($usersTable)->cascadeOnDelete();
            $table->foreignId('user_api_token_id')->constrained('user_api_tokens')->cascadeOnDelete();
            $table->text('token');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::dropIfExists('ai_console_tokens');
        Schema::create('ai_console_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained($usersTable)->cascadeOnDelete();
            $table->unsignedBigInteger('engine_id');
            $table->unsignedBigInteger('engine_token_id');
            $table->text('token');
            $table->timestamps();
        });
    }
};
