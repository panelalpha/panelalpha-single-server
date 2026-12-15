<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tools a conversation's user allowed for that conversation ("Allow for
 * this chat" on an approval card): their calls run without asking again.
 * The names are the Engine tool names without the `mcp_tools_` prefix and the
 * panel tools' own names; null is none.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ai_console_conversations', 'allowed_tools')) {
            return;
        }

        Schema::table('ai_console_conversations', function (Blueprint $table): void {
            $table->json('allowed_tools')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('ai_console_conversations', 'allowed_tools')) {
            Schema::table('ai_console_conversations', function (Blueprint $table): void {
                $table->dropColumn('allowed_tools');
            });
        }
    }
};
