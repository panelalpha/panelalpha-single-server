<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A user API token may be limited to some client addresses (Admin Area >
 * API & MCP, Client API Keys): `allowed_ips` lists IPv4/IPv6 addresses and
 * CIDR ranges; null (every token before this) allows any address. Only the
 * Admin Area sets and shows it; the user's own token answers never include it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_api_tokens', function (Blueprint $table): void {
            $table->json('allowed_ips')->nullable()->after('permissions');
        });
    }

    public function down(): void
    {
        Schema::table('user_api_tokens', function (Blueprint $table): void {
            $table->dropColumn('allowed_ips');
        });
    }
};
