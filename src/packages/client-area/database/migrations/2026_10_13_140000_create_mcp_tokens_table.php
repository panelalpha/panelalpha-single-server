<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which user each Connect AI token the panel minted belongs to (the Engine
 * mints every MCP token for its root admin). A token without a row is refused
 * by the `/mcp` gatekeeper. The plain-text token is never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::create('mcp_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignId('user_id')->constrained($usersTable)->cascadeOnDelete();
            // No FK: the `engines` table exists only in Multi.
            $table->unsignedBigInteger('engine_id');
            $table->unsignedBigInteger('engine_token_id');
            $table->string('name');
            $table->timestamps();

            $table->unique(['engine_id', 'engine_token_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_tokens');
    }
};
