<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The API tokens the panel issues to its users (paid editions): a REST token
 * for `<panel>/api/v1` or an MCP token for `<panel>/mcp`. Only the SHA-256
 * digest of the plain text `pa_<id>_<secret>` is kept; the plain text is shown
 * once. `permissions` lists the REST operation keys or MCP tool names the token
 * may call; null for every project operation.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::create('user_api_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignId('user_id')->constrained($usersTable)->cascadeOnDelete();
            $table->string('kind', 8);
            $table->string('name');
            $table->string('token_digest', 64);
            $table->json('permissions')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_api_tokens');
    }
};
