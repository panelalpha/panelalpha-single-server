<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A user's API key is a Sanctum token of the user model. The old keys keep
 * only a digest of another format, so they are dropped and made again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mcp_oauth_grants') && Schema::hasColumn('mcp_oauth_grants', 'user_api_token_id')) {
            DB::table('mcp_oauth_grants')->update(['user_api_token_id' => null]);
        }
        Schema::dropIfExists('user_api_tokens');
    }

    public function down(): void
    {
        // The keys are gone; the old table comes back empty with its own migrations.
    }
};
