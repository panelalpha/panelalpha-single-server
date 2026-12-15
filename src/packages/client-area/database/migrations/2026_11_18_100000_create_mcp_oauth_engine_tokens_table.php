<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maps an OAuth client and the user who approved it to the Engine MCP token
 * the panel minted for them. Stored encrypted: the panel sends it to the
 * Engine, and the client's Passport token never leaves the panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::create('mcp_oauth_engine_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignUuid('oauth_client_id')->constrained('oauth_clients')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained($usersTable)->cascadeOnDelete();
            $table->foreignId('mcp_token_id')->constrained('mcp_tokens')->cascadeOnDelete();
            $table->text('engine_token');
            $table->timestamps();

            $table->unique(['oauth_client_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_engine_tokens');
    }
};
