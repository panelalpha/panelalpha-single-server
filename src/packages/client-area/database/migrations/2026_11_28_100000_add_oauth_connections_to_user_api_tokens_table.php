<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An OAuth connection is a user MCP token made by the consent page.
 * `projects` limits the token (null: every project), `oauth_client_id` names
 * its client (null: made by hand), and once the grant's token is deleted the
 * connection ends instead of making a new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_api_tokens', function (Blueprint $table): void {
            $table->json('projects')->nullable()->after('permissions');
            $table->foreignUuid('oauth_client_id')->nullable()->after('projects')->constrained('oauth_clients')->nullOnDelete();
        });

        Schema::table('mcp_oauth_grants', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_api_token_id')->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_oauth_grants', function (Blueprint $table): void {
            $table->dropColumn('user_api_token_id');
        });

        Schema::table('user_api_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('oauth_client_id');
            $table->dropColumn('projects');
        });
    }
};
