<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A token may reach fewer of its owner's projects than all of them: the Community
 * panel's OAuth consent lets the user pick. `projects` holds the Engine
 * usernames picked; null (every token before this) means every project of the
 * owner. The scope sync keeps a token at the picked projects the owner still
 * has, and a project the owner gains later is not added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table): void {
            $table->json('projects')->nullable()->after('token_digest');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table): void {
            $table->dropColumn('projects');
        });
    }
};
