<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When each tool of `allowed_tools` was allowed for the conversation (tool
 * name => ISO 8601 time), shown beside the grant on the Permissions tab. A
 * tool allowed before this column existed has no time; null is none.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ai_console_conversations', 'allowed_tools_at')) {
            return;
        }

        Schema::table('ai_console_conversations', function (Blueprint $table): void {
            $table->json('allowed_tools_at')->nullable()->after('allowed_tools');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('ai_console_conversations', 'allowed_tools_at')) {
            Schema::table('ai_console_conversations', function (Blueprint $table): void {
                $table->dropColumn('allowed_tools_at');
            });
        }
    }
};
