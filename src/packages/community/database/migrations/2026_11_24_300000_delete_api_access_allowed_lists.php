<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * API access had a panel-wide list of the MCP tools and REST operations every
 * token was held to. A token's own limit is the only one, so the stored
 * lists go; nothing comes back on the way down, since every token keeps the
 * limit it was given.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')
            ->whereIn('name', ['userapp.api-access.mcp-allowed', 'userapp.api-access.rest-allowed'])
            ->delete();
    }

    public function down(): void {}
};
