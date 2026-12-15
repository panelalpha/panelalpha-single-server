<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SHA-256 digest of the plain-text token, so the `/mcp` gatekeeper can tell
 * apart tokens with the same id on two Engines. An adopted token has none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table): void {
            $table->string('token_digest', 64)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table): void {
            $table->dropColumn('token_digest');
        });
    }
};
