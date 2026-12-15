<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Connect AI token (an OAuth connection's too) may be limited to some
 * client addresses (Admin Area > API & MCP, Client API Keys): `allowed_ips`
 * lists IPv4/IPv6 addresses and CIDR ranges; null (every token before this)
 * allows any address. Only the Admin Area sets and shows it; `/api/mcp-tokens`
 * answers the Engine's token objects and never includes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table): void {
            $table->json('allowed_ips')->nullable()->after('projects');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table): void {
            $table->dropColumn('allowed_ips');
        });
    }
};
