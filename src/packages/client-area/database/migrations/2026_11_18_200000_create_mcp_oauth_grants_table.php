<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the user allowed an OAuth client on the consent page (every edition): the
 * projects (null: every project, new ones included) and the MCP tools (null:
 * every tool) its Engine token is minted with, and the choice behind them
 * (`access`, `areas`) to start the next consent from.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::create('mcp_oauth_grants', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignUuid('oauth_client_id')->constrained('oauth_clients')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained($usersTable)->cascadeOnDelete();
            $table->json('projects')->nullable();
            $table->json('commands')->nullable();
            $table->string('access', 32);
            $table->json('areas')->nullable();
            $table->timestamps();

            $table->unique(['oauth_client_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_grants');
    }
};
